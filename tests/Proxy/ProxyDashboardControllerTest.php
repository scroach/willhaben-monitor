<?php

declare(strict_types=1);

namespace App\Tests\Proxy;

use App\Controller\ProxyDashboardController;
use App\Entity\PremiumProxy;
use App\Message\RefreshProxiesMessage;
use App\Proxy\PremiumProxyRegistrar;
use App\Repository\PremiumProxyRepository;
use App\Service\SecretBox;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ProxyDashboardControllerTest extends TestCase
{
    public function testRefreshDispatchesMessageAndFlashesSuccess(): void
    {
        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });

        [$controller, $session] = $this->controller();
        $response = $controller->refresh(Request::create('/proxies/refresh', 'POST', ['_token' => 'valid']), $bus);

        $this->assertSame('/proxies', $response->headers->get('Location'));
        $this->assertInstanceOf(RefreshProxiesMessage::class, $dispatched[0] ?? null);
        $this->assertSame(['success' => ['Proxy refresh queued.']], $session->getFlashBag()->all());
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        [$controller, $session] = $this->controller(false);
        $controller->refresh(Request::create('/proxies/refresh', 'POST', ['_token' => 'bad']), $bus);

        $this->assertSame(['danger' => ['Invalid CSRF token.']], $session->getFlashBag()->all());
    }

    public function testAddPremiumRejectsInvalidUrlWithoutEchoingCredentials(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('save');
        $registrar = $this->registrarWithoutSave($repository);

        [$controller, $session] = $this->controller();
        $submitted = 'http://user:topsecret@bad-host-without-port';
        $controller->addPremium(
            Request::create('/proxies/premium', 'POST', [
                '_token' => 'valid',
                'label' => 'test',
                'proxy_url' => $submitted,
            ]),
            $registrar,
        );

        $flashes = $session->getFlashBag()->all();
        $encoded = json_encode($flashes, JSON_THROW_ON_ERROR);
        $this->assertSame(['danger' => ['Invalid premium proxy URL or label.']], $flashes);
        $this->assertStringNotContainsString($submitted, $encoded);
        $this->assertStringNotContainsString('topsecret', $encoded);
        $this->assertStringNotContainsString('@', $encoded);
    }

    public function testAddPremiumRejectsTooLongLabel(): void
    {
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->never())->method('save');
        $registrar = $this->registrarWithoutSave($repository);

        [$controller, $session] = $this->controller();
        $controller->addPremium(
            Request::create('/proxies/premium', 'POST', [
                '_token' => 'valid',
                'label' => str_repeat('a', 101),
                'proxy_url' => 'http://user:pass@premium.example.com:8080',
            ]),
            $registrar,
        );

        $this->assertSame(['danger' => ['Label must be at most 100 characters.']], $session->getFlashBag()->all());
    }

    public function testAddPremiumEncryptsValidUrl(): void
    {
        $saved = new \ArrayObject();
        $repository = $this->createStub(PremiumProxyRepository::class);
        $repository->method('findOneBy')->willReturn(null);
        $registrar = $this->registrar($repository, $saved);

        [$controller, $session] = $this->controller();
        $url = 'http://user:pass@premium.example.com:8080';
        $controller->addPremium(
            Request::create('/proxies/premium', 'POST', [
                '_token' => 'valid',
                'label' => 'new proxy',
                'proxy_url' => $url,
            ]),
            $registrar,
        );

        $this->assertSame(['success' => ['Premium proxy saved.']], $session->getFlashBag()->all());
        $this->assertCount(1, $saved);
        $proxy = $saved[0];
        $this->assertInstanceOf(PremiumProxy::class, $proxy);
        $this->assertSame('premium.example.com:8080', $proxy->getHostPort());
        $this->assertSame('new proxy', $proxy->getLabel());
        $this->assertNotSame($url, $proxy->getEncryptedUrl());
    }

    public function testToggleAndDeletePremiumProxy(): void
    {
        $proxy = (new PremiumProxy())->setHostPort('premium.example.com:8080')->setEnabled(true);
        $repository = $this->createMock(PremiumProxyRepository::class);
        $repository->expects($this->atLeastOnce())->method('find')->with(5)->willReturn($proxy);
        $repository->expects($this->once())->method('save')->with($proxy, true);
        $repository->expects($this->once())->method('remove')->with($proxy, true);

        [$controller, $session] = $this->controller();
        $controller->togglePremium(5, Request::create('/proxies/premium/5/toggle', 'POST', ['_token' => 'valid']), $repository);
        $this->assertFalse($proxy->isEnabled());

        $controller->deletePremium(5, Request::create('/proxies/premium/5/delete', 'POST', ['_token' => 'valid']), $repository);
        $this->assertSame(
            ['success' => ['Premium proxy updated.', 'Premium proxy deleted.']],
            $session->getFlashBag()->all(),
        );
    }

    /**
     * @param \ArrayObject<int, PremiumProxy> $saved
     */
    private function registrar(PremiumProxyRepository $repository, \ArrayObject $saved): PremiumProxyRegistrar
    {
        $repository->method('save')->willReturnCallback(
            static function (PremiumProxy $proxy) use ($saved): void {
                $saved->append($proxy);
            },
        );

        return new PremiumProxyRegistrar(
            $repository,
            new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))),
        );
    }

    private function registrarWithoutSave(PremiumProxyRepository $repository): PremiumProxyRegistrar
    {
        return new PremiumProxyRegistrar(
            $repository,
            new SecretBox(base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))),
        );
    }

    /**
     * @return array{ProxyDashboardController, Session}
     */
    private function controller(bool $csrfValid = true): array
    {
        $session = new Session(new MockArraySessionStorage());
        $requestStack = new RequestStack();
        $request = Request::create('/');
        $request->setSession($session);
        $requestStack->push($request);

        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/proxies');
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturn($csrfValid);

        $services = [
            'router' => $router,
            'request_stack' => $requestStack,
            'security.csrf.token_manager' => $csrf,
        ];
        $container = new class($services) implements ContainerInterface {
            /**
             * @param array<string, object> $services
             */
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): mixed
            {
                if (!isset($this->services[$id])) {
                    throw new \RuntimeException('Missing service '.$id);
                }

                return $this->services[$id];
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };

        $controller = new ProxyDashboardController();
        $controller->setContainer($container);

        return [$controller, $session];
    }
}
