<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Security\ContentSecurityPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ContentSecurityPolicyTest extends TestCase
{
    public function testPolicyCarriesTheNonceAndForbidsInlineScripts(): void
    {
        $policy = (new ContentSecurityPolicy())->build('abc123');

        self::assertStringContainsString("script-src 'self' 'nonce-abc123'", $policy);
        self::assertDoesNotMatchRegularExpression("/script-src [^;]*unsafe-inline/", $policy);
        self::assertStringContainsString("object-src 'none'", $policy);
        self::assertStringContainsString("frame-ancestors 'self'", $policy);
        self::assertStringContainsString('report-uri /csp-report', $policy);
    }

    public function testEnforceModeEnforcesOnlyTheListedAreas(): void
    {
        $csp = new ContentSecurityPolicy('enforce', ['game']);

        self::assertSame(ContentSecurityPolicy::HEADER_ENFORCE, $csp->headerFor('game'));
        self::assertSame(ContentSecurityPolicy::HEADER_REPORT, $csp->headerFor('admin'));
        self::assertNull($csp->headerFor(null));
    }

    public function testReportAndOffModes(): void
    {
        self::assertSame(ContentSecurityPolicy::HEADER_REPORT, (new ContentSecurityPolicy('report', ['game']))->headerFor('game'));
        self::assertNull((new ContentSecurityPolicy('off'))->headerFor('game'));
    }

    public function testAreaComesFromTheControllerNamespace(): void
    {
        $csp = new ContentSecurityPolicy();
        $request = static fn(string $controller) => new Request(attributes: ['_controller' => $controller]);

        self::assertSame('game', $csp->areaOf($request('App\Controller\Game\OverviewController::show')));
        self::assertSame('admin', $csp->areaOf($request('App\Controller\Admin\ConfigController::show')));
        self::assertNull($csp->areaOf($request('App\Controller\HealthController')));
        self::assertNull($csp->areaOf(new Request()));
    }

    /** the wiki SSO hand-off opens exactly the wiki origin as form target, for that response only */
    public function testExtraSourcesAreMergedPerResponse(): void
    {
        $nonce = new \App\Security\CspNonce();
        $nonce->allowSource('form-action', 'https://wiki.example.org:8443/sso/login?x=1');
        $nonce->allowSource('form-action', 'javascript:alert(1)');
        $nonce->allowSource('form-action', 'ftp://files.example.org/');

        self::assertSame(['form-action' => ['https://wiki.example.org:8443']], $nonce->sources());

        $policy = (new ContentSecurityPolicy())->build('n', [], $nonce->sources());
        self::assertStringContainsString("form-action 'self' https://wiki.example.org:8443;", $policy);
        self::assertStringContainsString("script-src 'self' 'nonce-n';", $policy);

        $nonce->reset();
        self::assertSame([], $nonce->sources());
        self::assertStringContainsString("form-action 'self';", (new ContentSecurityPolicy())->build('n', [], $nonce->sources()));
    }

    /** the import map is allowed by its content hash (stable markup for Turbo), next to the nonce */
    public function testInlineScriptIsAllowedByHash(): void
    {
        $content = '{"imports":{"a":"/a.js"}}';
        $hash = "'sha256-" . base64_encode(hash('sha256', $content, true)) . "'";
        $nonce = new \App\Security\CspNonce();
        $nonce->allowInlineScript($content);
        $nonce->allowInlineScript($content);

        self::assertSame(['script-src' => [$hash]], $nonce->sources());

        $policy = (new ContentSecurityPolicy())->build('n', [], $nonce->sources());
        self::assertStringContainsString("script-src 'self' 'nonce-n' " . $hash . ';', $policy);

        $nonce->reset();
        self::assertSame([], $nonce->sources());
    }
}
