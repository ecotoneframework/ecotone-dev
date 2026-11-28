<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Http\OpenSwooleResponseBody;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @internal
 */
final class OpenSwooleResponseBodyTest extends TestCase
{
    public function test_a_file_response_such_as_a_stylesheet_served_in_development_is_sent_as_the_file(): void
    {
        $stylesheet = tempnam(sys_get_temp_dir(), 'pulse-css');
        file_put_contents($stylesheet, 'body{color:red}');

        $body = OpenSwooleResponseBody::of(new BinaryFileResponse($stylesheet));

        self::assertSame($stylesheet, $body->file);
        self::assertSame('', $body->content);
        unlink($stylesheet);
    }

    public function test_a_streamed_response_is_sent_with_everything_it_streams(): void
    {
        $body = OpenSwooleResponseBody::of(new StreamedResponse(static function (): void {
            echo 'first ';
            echo 'second';
        }));

        self::assertNull($body->file);
        self::assertSame('first second', $body->content);
    }

    public function test_a_plain_response_is_sent_with_its_content(): void
    {
        $body = OpenSwooleResponseBody::of(new Response('<p>Pulse</p>'));

        self::assertNull($body->file);
        self::assertSame('<p>Pulse</p>', $body->content);
    }
}
