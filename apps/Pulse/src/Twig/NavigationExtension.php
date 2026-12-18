<?php

declare(strict_types=1);

namespace App\Twig;

use App\DeadLetter\DeadLetterOverview;
use App\Snapshot\ServiceSnapshot;
use App\Snapshot\Snapshots;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class NavigationExtension extends AbstractExtension
{
    public function __construct(private readonly Snapshots $snapshots)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('nav_failed_messages', $this->failedMessages(...)),
            new TwigFunction('nav_services', $this->services(...)),
        ];
    }

    /**
     * @return array{messages: int, groups: int}
     */
    public function failedMessages(?string $service = null, ?string $tenant = null): array
    {
        return self::countedIn(array_values(array_filter(
            $this->snapshots->scopes(),
            static fn (ServiceSnapshot $scope): bool => ($service === null || $scope->service === $service) && ($tenant === null || $scope->tenant === $tenant),
        )));
    }

    /**
     * @return list<array{name: string, status: string, failed: array{messages: int, groups: int}}>
     */
    public function services(): array
    {
        $scopes = [];
        foreach ($this->snapshots->scopes() as $scope) {
            $scopes[$scope->service][] = $scope;
        }

        return array_map(static fn (ServiceSnapshot $snapshot): array => [
            'name' => $snapshot->service,
            'status' => $snapshot->connection()->value,
            'failed' => self::countedIn($scopes[$snapshot->service] ?? []),
        ], $this->snapshots->all());
    }

    /**
     * @param list<ServiceSnapshot> $scopes
     * @return array{messages: int, groups: int}
     */
    private static function countedIn(array $scopes): array
    {
        return ['messages' => DeadLetterOverview::total($scopes), 'groups' => DeadLetterOverview::failures($scopes)];
    }
}
