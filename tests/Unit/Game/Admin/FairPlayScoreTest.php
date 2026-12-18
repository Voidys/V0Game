<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Admin;

use App\Game\Admin\AbuseReport\HostingRanges;
use App\Game\Admin\AbuseReport\SuspicionScore;
use PHPUnit\Framework\TestCase;

/** Weights of the fair-play signals and the offline VPN / hosting range list. */
final class FairPlayScoreTest extends TestCase
{
    public function testPushPointsNeedTheMinimumFightsAndGrowWhenRecycled(): void
    {
        $scorer = new SuspicionScore();
        $this->assertSame([], $scorer->score([
            'pushFights'   => 2,
            'moonShots'    => 2,
            'pushRecycled' => 5,
        ])['parts']);
        $this->assertSame(['sig_push' => 15], $scorer->score(['pushFights' => 3])['parts']);
        $this->assertSame(['sig_push' => 15], $scorer->score(['moonShots' => 4])['parts']);
        $this->assertSame(['sig_push' => 25], $scorer->score([
            'pushFights'   => 3,
            'pushRecycled' => 1,
        ])['parts']);
    }

    public function testYoungChainAndVolumeWeights(): void
    {
        $scorer = new SuspicionScore();
        $this->assertSame(15, $scorer->score(['young' => true])['score']);
        $this->assertSame(10, $scorer->score(['chain' => true])['score']);
        $this->assertSame(0, $scorer->score(['marketVolume' => 49999])['score']);
        $this->assertSame(10, $scorer->score(['marketVolume' => 50000])['score']);
        $this->assertSame(20, $scorer->score(['marketVolume' => 500000])['score']);
        $this->assertSame(20, $scorer->score(['marketVolume' => 9000000])['score']);
    }

    public function testHostingRangeCountsLessThanAPlainSharedIp(): void
    {
        $scorer = new SuspicionScore();
        $this->assertSame(['sig_hosting' => 10], $scorer->score(['ip' => true, 'hosting' => true])['parts']);
        $this->assertSame(['sig_hosting' => 3], $scorer->score(['subnet' => true, 'hosting' => true])['parts']);
        $this->assertSame(['ip' => 30], $scorer->score(['ip' => true, 'hosting' => false])['parts']);
        // a device match is not weakened by the IP range
        $this->assertSame(30, $scorer->score(['device' => true, 'hosting' => true])['score']);
    }

    public function testHostingRangesParseAndMatchIpv4AndIpv6(): void
    {
        $ranges = new HostingRanges("# comment\n10.20.0.0/16, 192.0.2.7\nnot-an-ip\n2001:db8::/32 # tail\n10.30.0.0/99");

        $this->assertFalse($ranges->isEmpty());
        $this->assertTrue($ranges->contains('10.20.255.1'));
        $this->assertFalse($ranges->contains('10.21.0.1'));
        $this->assertTrue($ranges->contains('192.0.2.7'));
        $this->assertFalse($ranges->contains('192.0.2.8'));
        $this->assertTrue($ranges->contains('2001:db8:1::5'));
        $this->assertFalse($ranges->contains('2001:db9::1'));
        $this->assertFalse($ranges->contains('10.30.0.1'), 'a prefix longer than the address is ignored');
        $this->assertFalse($ranges->contains(''));
        $this->assertTrue((new HostingRanges(''))->isEmpty());
        $this->assertTrue((new HostingRanges('172.16.0.0/12'))->contains('172.31.1.1'));
        $this->assertFalse((new HostingRanges('172.16.0.0/12'))->contains('172.32.0.1'));
    }
}
