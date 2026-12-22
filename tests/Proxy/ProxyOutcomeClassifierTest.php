<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Enum\ProxyOutcome;
use App\Enum\ProxyTarget;
use App\Proxy\ProxyOutcomeClassifier;
use PHPUnit\Framework\TestCase;

final class ProxyOutcomeClassifierTest extends TestCase
{
    private ProxyOutcomeClassifier $classifier;

    protected function setUp(): void
    {
        $this->classifier = new ProxyOutcomeClassifier();
    }

    public function testClean2xxIsSuccess(): void
    {
        $this->assertSame(
            ProxyOutcome::SUCCESS,
            $this->classifier->classify(200, null, '<html>listings</html>', ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function test403IsBlocked(): void
    {
        $this->assertSame(
            ProxyOutcome::BLOCKED,
            $this->classifier->classify(403, null, '', ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function test429IsBlocked(): void
    {
        $this->assertSame(
            ProxyOutcome::BLOCKED,
            $this->classifier->classify(429, null, '', ProxyTarget::IMMOSCOUT_SEARCH),
        );
    }

    public function testBlockMarkerIn200BodyIsBlocked(): void
    {
        $body = '<html><body>IP-Adresse wurde blockiert</body></html>';

        $this->assertSame(
            ProxyOutcome::BLOCKED,
            $this->classifier->classify(200, null, $body, ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function testEnglishBlockMarkerInBodyIsBlocked(): void
    {
        $this->assertSame(
            ProxyOutcome::BLOCKED,
            $this->classifier->classify(200, null, 'Sorry, your IP address is blocked', ProxyTarget::WILLHABEN_IMAGE),
        );
    }

    public function testCaptchaOn200IsBlocked(): void
    {
        $this->assertSame(
            ProxyOutcome::BLOCKED,
            $this->classifier->classify(200, null, '<div class="g-recaptcha">CAPTCHA</div>', ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function test404IsTargetError(): void
    {
        $this->assertSame(
            ProxyOutcome::TARGET_ERROR,
            $this->classifier->classify(404, null, 'Not found', ProxyTarget::IMMOSCOUT_SEARCH),
        );
    }

    public function testTarget5xxIsTargetError(): void
    {
        $this->assertSame(
            ProxyOutcome::TARGET_ERROR,
            $this->classifier->classify(500, null, 'Internal Server Error', ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function testGateway5xxWithBodyIsTargetError(): void
    {
        $this->assertSame(
            ProxyOutcome::TARGET_ERROR,
            $this->classifier->classify(503, null, 'Service maintenance page', ProxyTarget::WILLHABEN_SEARCH),
        );
    }

    public function testBodyless502IsNetworkError(): void
    {
        $this->assertSame(
            ProxyOutcome::NETWORK_ERROR,
            $this->classifier->classify(502, null, null, ProxyTarget::WILLHABEN_IMAGE),
        );
    }

    public function test407IsNetworkError(): void
    {
        $this->assertSame(
            ProxyOutcome::NETWORK_ERROR,
            $this->classifier->classify(407, null, '', ProxyTarget::DIRECT_IMAGE),
        );
    }

    public function testConnectExceptionMessageIsNetworkError(): void
    {
        $this->assertSame(
            ProxyOutcome::NETWORK_ERROR,
            $this->classifier->classify(
                null,
                'GuzzleHttp\\Exception\\ConnectException: cURL error 7: Failed to connect to proxy port 8080',
                null,
                ProxyTarget::WILLHABEN_SEARCH,
            ),
        );
    }

    public function testTimeoutErrorIsNetworkError(): void
    {
        $this->assertSame(
            ProxyOutcome::NETWORK_ERROR,
            $this->classifier->classify(null, 'Operation timed out after 30000 milliseconds', null, ProxyTarget::WILLHABEN_IMAGE),
        );
    }

    public function testProxyConnectRelatedMessageIsNetworkError(): void
    {
        $this->assertSame(
            ProxyOutcome::NETWORK_ERROR,
            $this->classifier->classify(null, 'ProxyConnect error: cannot tunnel to target', null, ProxyTarget::WILLHABEN_SEARCH),
        );
    }
}
