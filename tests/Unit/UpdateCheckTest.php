<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Runtime\RuntimeContext;
use App\Runtime\UpdateCheck;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Pins the admin update notice: a newer release is detected, and the "Requires PHP x.y" line of its release notes
 * (written by release.yml from composer.json) warns when this server's PHP is too old for it.
 */
final class UpdateCheckTest extends TestCase
{
    /** @return array<string, mixed> */
    private function check(string $tag, string $body): array
    {
        $http = new MockHttpClient(new MockResponse((string) json_encode([
            'tag_name'     => $tag,
            'name'         => $tag,
            'html_url'     => 'https://github.com/Voidys/V0Game/releases/tag/' . $tag,
            'published_at' => '2026-12-18T00:00:00Z',
            'body'         => $body,
        ])));
        $check = new UpdateCheck($http, new ArrayAdapter(), new NullLogger(), new RuntimeContext(dirname(__DIR__, 2)));

        return $check->status(false, '1.26.19');
    }

    public function testNewerReleaseNeedingNewerPhpWarns(): void
    {
        $status = $this->check('v1.26.20', "**Requires PHP 99.1** or newer, for the web server and the cron job.\n\n## Installing");

        $this->assertTrue($status['newer']);
        $this->assertSame('99.1', $status['phpRequired']);
        $this->assertTrue($status['phpTooOld']);
        $this->assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $status['phpRunning']);
    }

    public function testRequirementMetByThisPhpDoesNotWarn(): void
    {
        $status = $this->check('v1.26.20', 'Requires PHP ≥ 8.5');

        $this->assertSame('8.5', $status['phpRequired']);
        $this->assertFalse($status['phpTooOld']);
    }

    public function testNotesWithoutRequirementOrNoNewerReleaseDoNotWarn(): void
    {
        $this->assertFalse($this->check('v1.26.20', '## Installing')['phpTooOld']);
        $this->assertFalse($this->check('v1.26.19', 'Requires PHP 99.1')['phpTooOld']);
    }
}
