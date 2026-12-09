<?php

/*
 * licence Apache-2.0
 */

declare(strict_types=1);

/**
 * Gives one parallel test worker its own databases, RabbitMQ virtual host, Redis database and SQS region,
 * so workers running at the same time do not drop each other's tables or read each other's messages.
 * ParaTest numbers its workers from 1 in the TEST_TOKEN environment variable.
 */
return static function (int $worker): void {
    $name = 'ecotone_worker_' . $worker;
    $environment = static function (string $variable, string $value): void {
        putenv($variable . '=' . $value);
        $_ENV[$variable] = $value;
        $_SERVER[$variable] = $value;
    };
    $withPath = static function (array $dsn, string $path): string {
        return $dsn['scheme'] . '://'
            . (isset($dsn['user']) ? $dsn['user'] . (isset($dsn['pass']) ? ':' . $dsn['pass'] : '') . '@' : '')
            . $dsn['host'] . (isset($dsn['port']) ? ':' . $dsn['port'] : '')
            . '/' . $path
            . (isset($dsn['query']) ? '?' . $dsn['query'] : '');
    };
    $refuse = static function (string $variable, string $reason): never {
        fwrite(STDERR, "Parallel test worker could not get its own resource for {$variable}: {$reason}\nRun the suite one process at a time with vendor/bin/phpunit --no-coverage, or fix the service and start the parallel run again.\n");
        exit(1);
    };

    if (getenv('ECOTONE_PARALLEL_TEST_WORKER') === (string) $worker) {
        return;
    }
    $environment('ECOTONE_PARALLEL_TEST_WORKER', (string) $worker);

    // What earlier runs left in the worker's own temporary directory is removed: caches and proxies add up to
    // hundreds of megabytes for each worker.
    $temporaryDirectory = rtrim(getenv('TMPDIR') ?: '/tmp', '/') . '/' . $name;
    if (is_dir($temporaryDirectory)) {
        $leftBehind = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporaryDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($leftBehind as $file) {
            $file->isDir() && ! $file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
    } else {
        @mkdir($temporaryDirectory, 0777, true);
    }
    $environment('TMPDIR', $temporaryDirectory);

    $createdDatabases = [];
    foreach (['DATABASE_DSN', 'SECONDARY_DATABASE_DSN', 'DATABASE_MYSQL', 'DATABASE_MARIADB'] as $variable) {
        $value = getenv($variable);
        if ($value === false || $value === '') {
            continue;
        }
        $dsn = parse_url($value);
        if ($dsn === false || ! isset($dsn['scheme'], $dsn['host']) || ! in_array($dsn['scheme'], ['pgsql', 'mysql'], true)) {
            continue;
        }
        $server = $dsn['scheme'] . '://' . $dsn['host'] . ':' . ($dsn['port'] ?? '');
        if (! isset($createdDatabases[$server])) {
            try {
                if ($dsn['scheme'] === 'pgsql') {
                    $connection = new PDO("pgsql:host={$dsn['host']};port=" . ($dsn['port'] ?? 5432) . ';dbname=' . ltrim($dsn['path'] ?? '/postgres', '/'), $dsn['user'] ?? '', $dsn['pass'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    if ($connection->query("SELECT 1 FROM pg_database WHERE datname = '{$name}'")->fetchColumn() === false) {
                        $connection->exec("CREATE DATABASE {$name}");
                    }
                } else {
                    $connection = new PDO("mysql:host={$dsn['host']};port=" . ($dsn['port'] ?? 3306), 'root', $dsn['pass'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                    $connection->exec("CREATE DATABASE IF NOT EXISTS {$name}");
                    $connection->exec("GRANT ALL PRIVILEGES ON {$name}.* TO '" . ($dsn['user'] ?? 'ecotone') . "'@'%'");
                }
            } catch (PDOException $exception) {
                $refuse($variable, "database {$name} could not be created on {$dsn['host']} ({$exception->getMessage()}).");
            }
            $createdDatabases[$server] = true;
        }
        $environment($variable, $withPath($dsn, $name));
    }

    $rabbit = getenv('RABBIT_HOST');
    if ($rabbit !== false && $rabbit !== '') {
        $dsn = parse_url($rabbit);
        $user = $dsn['user'] ?? 'guest';
        $password = $dsn['pass'] ?? 'guest';
        // The virtual host is deleted first: the queues every earlier run declared in it would otherwise stay, and
        // the broker runs out of file descriptors after enough runs.
        $requests = [
            ['DELETE', '/api/vhosts/' . $name, ''],
            ['PUT', '/api/vhosts/' . $name, '{}'],
            ['PUT', '/api/permissions/' . $name . '/' . rawurlencode($user), '{"configure":".*","write":".*","read":".*"}'],
        ];
        foreach ($requests as [$method, $path, $body]) {
            $request = curl_init('http://' . $dsn['host'] . ':15672' . $path);
            curl_setopt_array($request, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERPWD => $user . ':' . $password, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => ['content-type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            curl_exec($request);
            $status = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
            if ($method === 'PUT' && ($status < 200 || $status >= 300)) {
                $refuse('RABBIT_HOST', "virtual host {$name} could not be created through the management API of {$dsn['host']}:15672 (HTTP {$status}).");
            }
        }
        $environment('RABBIT_HOST', $withPath(['user' => $user, 'pass' => $password] + $dsn, $name));
    }

    $redis = getenv('REDIS_DSN');
    if ($redis !== false && $redis !== '') {
        $server = parse_url($redis);
        try {
            $connection = new Redis();
            $connection->connect($server['host'], $server['port'] ?? 6379);
            $connection->select($worker);
            $connection->flushDB();
            $connection->close();
        } catch (RedisException $exception) {
            $refuse('REDIS_DSN', "Redis has no database {$worker} ({$exception->getMessage()}). The compose file starts Redis with 64 databases: recreate the container with docker compose up -d redis, or run with fewer processes.");
        }
        $environment('REDIS_DSN', $redis . (str_contains($redis, '?') ? '&' : '?') . 'database=' . $worker);
    }

    $sqs = getenv('SQS_DSN');
    if ($sqs !== false && $sqs !== '') {
        $regions = ['us-east-2', 'us-west-1', 'us-west-2', 'eu-west-1', 'eu-west-2', 'eu-west-3', 'eu-central-1', 'eu-north-1', 'ap-south-1', 'ap-southeast-1', 'ap-southeast-2', 'ap-northeast-1', 'ap-northeast-2', 'sa-east-1', 'ca-central-1', 'ap-east-1', 'me-south-1', 'af-south-1', 'eu-south-1', 'ap-northeast-3', 'ap-southeast-3', 'eu-central-2', 'me-central-1'];
        if (! isset($regions[$worker - 1])) {
            $refuse('SQS_DSN', 'there are ' . count($regions) . ' regions to give to workers. Run with at most ' . count($regions) . ' processes.');
        }
        $environment('SQS_DSN', preg_replace('/region=[^&]*/', 'region=' . $regions[$worker - 1], $sqs));
    }
};
