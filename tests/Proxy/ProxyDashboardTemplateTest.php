<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Proxy\PremiumBudget;
use App\Proxy\ProxyDashboardStats;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ProxyDashboardTemplateTest extends TestCase
{
    public function testRenderingNeverContainsCredentialsOrCiphertext(): void
    {
        $now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));
        $premium = ProxyDashboardStats::buildPremiumBudget(
            ['willhaben_search' => 100_000_000, 'willhaben_image' => 50_000_000],
            new PremiumBudget(),
            true,
            1,
        );

        $viewModel = [
            'pool' => ['total' => 5, 'healthy' => 3, 'cooling' => 1, 'dead' => 1],
            'direct' => [
                'exists' => true,
                'state' => 'cooling',
                'cooldownUntil' => $now->modify('+4 minutes'),
                'remainingMinutes' => 4,
            ],
            'lastRefresh' => [
                'startedAt' => $now->modify('-10 minutes'),
                'finishedAt' => $now->modify('-9 minutes'),
                'status' => 'success',
                'fetchedCount' => 7,
                'checkedCount' => 6,
                'verifiedCount' => 2,
                'error' => null,
            ],
            'targets' => [
                [
                    'target' => 'willhaben_search',
                    'total' => 10,
                    'successCount' => 8,
                    'rate' => 80.0,
                    'avgLatencyMs' => 123.0,
                ],
            ],
            'proxies' => [
                [
                    'hostPort' => '1.2.3.4:8080',
                    'total' => 10,
                    'successCount' => 8,
                    'rate' => 80.0,
                    'avgLatencyMs' => 123.0,
                    'state' => 'healthy',
                ],
            ],
            'cooldowns' => [
                [
                    'proxyUrl' => '5.6.7.8:3128',
                    'cooldownUntil' => $now->modify('+2 minutes'),
                    'remainingMinutes' => 2,
                ],
            ],
            'premium' => $premium,
            'premiumProxies' => [
                [
                    'id' => 1,
                    'label' => 'primary',
                    'hostPort' => 'premium.example.com:8080',
                    'enabled' => true,
                    'createdAt' => $now->modify('-1 day'),
                ],
            ],
            'premiumKeyConfigured' => false,
            'premiumProxyLabel' => 'my label',
        ];

        $loader = new FilesystemLoader([dirname(__DIR__, 2).'/templates']);
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $name, array $params = []): string => '/'.$name));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'csrf-'.$id));
        $twig->addGlobal('app', new class {
            public array $flashes = [];
            public ?object $request = null;
        });

        $html = $twig->render('proxies.twig', $viewModel);

        $this->assertStringContainsString('Free pool', $html);
        $this->assertStringContainsString('Refresh proxies now!', $html);
        $this->assertStringContainsString('0.450 GB', $html);
        $this->assertStringContainsString('0.360 GB', $html);
        $this->assertStringContainsString('0.100 GB / 0.270 GB', $html);
        $this->assertStringContainsString('premium.example.com:8080', $html);
        $this->assertStringContainsString('confirm(', $html);
        $this->assertStringContainsString('class="form-text"', $html);
        $this->assertStringContainsString('Format: <code>[scheme://]user:password@host:port</code>', $html);
        $this->assertStringContainsString('scheme is optional and defaults to <code>http://</code>', $html);
        $this->assertStringContainsString('encrypted at rest and never shown again', $html);
        $this->assertStringContainsString('label is optional', $html);
        $this->assertStringContainsString('user:password@gateway.example.com:7777', $html);
        $this->assertStringContainsString('http://user:password@gateway.example.com:7777', $html);
        $this->assertStringContainsString('socks5://user:password@host:1080', $html);
        $this->assertStringContainsString('PREMIUM_PROXY_KEY is not configured.', $html);
        $this->assertStringContainsString('value="my label"', $html);
        $this->assertStringNotContainsString('supersecret', $html);
        $this->assertStringNotContainsString('proxyuser', $html);
        $this->assertStringNotContainsString('encryptedUrl', $html);
    }

    public function testRenderHidesKeyWarningWhenConfigured(): void
    {
        $now = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('UTC'));
        $premium = ProxyDashboardStats::buildPremiumBudget([], new PremiumBudget(), false, 0);
        $viewModel = [
            'pool' => ['total' => 0, 'healthy' => 0, 'cooling' => 0, 'dead' => 0],
            'direct' => ['exists' => false, 'state' => null, 'cooldownUntil' => null, 'remainingMinutes' => null],
            'lastRefresh' => null,
            'targets' => [],
            'proxies' => [],
            'cooldowns' => [],
            'premium' => $premium,
            'premiumProxies' => [],
            'premiumKeyConfigured' => true,
            'premiumProxyLabel' => '',
        ];

        $loader = new FilesystemLoader([dirname(__DIR__, 2).'/templates']);
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('path', static fn (string $name, array $params = []): string => '/'.$name));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'csrf-'.$id));
        $twig->addGlobal('app', new class {
            public array $flashes = [];
            public ?object $request = null;
        });

        $html = $twig->render('proxies.twig', $viewModel);

        $this->assertStringNotContainsString('PREMIUM_PROXY_KEY is not configured.', $html);
        $this->assertStringContainsString('user:password@gateway.example.com:7777', $html);
    }
}
