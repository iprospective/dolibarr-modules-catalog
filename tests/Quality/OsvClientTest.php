<?php

namespace App\Tests\Quality;

use App\Quality\Audit\OsvClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OsvClientTest extends TestCase
{
    public function testAnswersAreKeptForTheirTimeToLiveOnly(): void
    {
        $file = sys_get_temp_dir().'/osv-test-'.bin2hex(random_bytes(4)).'.json';
        $lib = ['ecosystem' => 'Packagist', 'name' => 'acme/lib', 'version' => '1.0.0'];
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls) {
            ++$calls;

            return new MockResponse(json_encode(['results' => [['vulns' => [['id' => 'GHSA-test']]]]]));
        });
        try {
            (new OsvClient($http, $file))->vulnerabilities([$lib]);
            $again = (new OsvClient($http, $file))->vulnerabilities([$lib]);
            self::assertSame(1, $calls, 'kept within its time to live');
            self::assertSame('GHSA-test', $again['Packagist:acme/lib@1.0.0'][0]['id']);

            (new OsvClient($http, $file, -1))->vulnerabilities([$lib]);
            self::assertSame(2, $calls, 'asked again once expired');

            file_put_contents($file, json_encode(['Packagist:acme/lib@1.0.0' => []])); // first format, no date
            (new OsvClient($http, $file))->vulnerabilities([$lib]);
            self::assertSame(3, $calls, 'an answer without its date is asked again');
        } finally {
            @unlink($file);
        }
    }
}
