<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\EventListener;

use App\EventListener\TurboFormResponseListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A 200 HTML answer to a Turbo form submission (non-GET with X-Turbo-Request-Id) becomes 422, so Turbo renders it;
 * everything else keeps its status.
 */
final class TurboFormResponseListenerTest extends TestCase
{
    private function submit(string $method, bool $turbo, Response $response, int $type = HttpKernelInterface::MAIN_REQUEST): int
    {
        $request = Request::create('/game/fleet/step1', $method);
        if ($turbo) {
            $request->headers->set(TurboFormResponseListener::TURBO_HEADER, 'abc-123');
        }
        (new TurboFormResponseListener())(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, $response));

        return $response->getStatusCode();
    }

    private function html(int $status = 200): Response
    {
        return new Response('<html></html>', $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    #[DataProvider('unsafeMethods')]
    public function testHtmlAnswerToTurboFormSubmissionBecomes422(string $method): void
    {
        self::assertSame(422, $this->submit($method, true, $this->html()));
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
    }

    public function testGetStaysUntouched(): void
    {
        self::assertSame(200, $this->submit('GET', true, $this->html()));
    }

    public function testRequestWithoutTurboHeaderStaysUntouched(): void
    {
        self::assertSame(200, $this->submit('POST', false, $this->html()));
    }

    public function testRedirectStaysUntouched(): void
    {
        self::assertSame(302, $this->submit('POST', true, new RedirectResponse('/game/overview')));
    }

    public function testJsonStaysUntouched(): void
    {
        self::assertSame(200, $this->submit('POST', true, new JsonResponse(['ok' => true])));
    }

    public function testNon200StatusStaysUntouched(): void
    {
        self::assertSame(403, $this->submit('POST', true, $this->html(403)));
        self::assertSame(201, $this->submit('POST', true, $this->html(201)));
    }

    public function testSubRequestStaysUntouched(): void
    {
        self::assertSame(200, $this->submit('POST', true, $this->html(), HttpKernelInterface::SUB_REQUEST));
    }
}
