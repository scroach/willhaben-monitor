<?php

declare(strict_types=1);

namespace App\Controller;

use App\Message\RefreshProxiesMessage;
use App\Proxy\PremiumProxyEncryptionException;
use App\Proxy\PremiumProxyRegistrar;
use App\Proxy\ProxyDashboardStats;
use App\Repository\PremiumProxyRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class ProxyDashboardController extends AbstractController
{
    #[Route('/proxies', name: 'proxies_dashboard', methods: ['GET'])]
    public function index(ProxyDashboardStats $stats, ?Request $request = null): Response
    {
        $label = '';
        if ($request !== null && $request->hasSession()) {
            $stored = $request->getSession()->remove('premium_proxy_label');
            if (is_string($stored)) {
                $label = $stored;
            }
        }

        return $this->render('proxies.twig', $stats->build() + ['premiumProxyLabel' => $label]);
    }

    #[Route('/proxies/refresh', name: 'proxies_refresh', methods: ['POST'])]
    public function refresh(Request $request, MessageBusInterface $bus): Response
    {
        if (!$this->isCsrfTokenValid('proxies_refresh', $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirectToRoute('proxies_dashboard');
        }

        $bus->dispatch(new RefreshProxiesMessage());
        $this->addFlash('success', 'Proxy refresh queued.');

        return $this->redirectToRoute('proxies_dashboard');
    }

    #[Route('/proxies/premium', name: 'proxies_premium_add', methods: ['POST'])]
    public function addPremium(Request $request, PremiumProxyRegistrar $registrar, ?LoggerInterface $logger = null): Response
    {
        if (!$this->isCsrfTokenValid('proxies_premium', $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirectToRoute('proxies_dashboard');
        }

        $label = trim($request->request->getString('label'));
        $url = trim($request->request->getString('proxy_url'));

        try {
            $registrar->add($url, $label !== '' ? $label : null);
        } catch (\InvalidArgumentException $exception) {
            $this->rememberPremiumLabel($request, $label);
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('proxies_dashboard');
        } catch (PremiumProxyEncryptionException $exception) {
            $this->rememberPremiumLabel($request, $label);
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('proxies_dashboard');
        } catch (\Throwable $exception) {
            $this->rememberPremiumLabel($request, $label);
            $logger?->error('Failed to save premium proxy: {exceptionClass}', [
                'exceptionClass' => $exception::class,
            ]);
            $this->addFlash('danger', 'Could not save the premium proxy due to a storage error.');

            return $this->redirectToRoute('proxies_dashboard');
        }

        $this->addFlash('success', 'Premium proxy saved.');

        return $this->redirectToRoute('proxies_dashboard');
    }

    private function rememberPremiumLabel(Request $request, string $label): void
    {
        if ($label === '' || mb_strlen($label) > PremiumProxyRegistrar::LABEL_MAX_LENGTH || !$request->hasSession()) {
            return;
        }

        $request->getSession()->set('premium_proxy_label', $label);
    }

    #[Route('/proxies/premium/{id}/toggle', name: 'proxies_premium_toggle', methods: ['POST'])]
    public function togglePremium(int $id, Request $request, PremiumProxyRepository $proxies): Response
    {
        if (!$this->isCsrfTokenValid('proxies_toggle', $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirectToRoute('proxies_dashboard');
        }

        $proxy = $proxies->find($id);
        if ($proxy === null) {
            throw new NotFoundHttpException('Premium proxy not found.');
        }

        $proxy->setEnabled(!$proxy->isEnabled());
        $proxies->save($proxy, true);
        $this->addFlash('success', 'Premium proxy updated.');

        return $this->redirectToRoute('proxies_dashboard');
    }

    #[Route('/proxies/premium/{id}/delete', name: 'proxies_premium_delete', methods: ['POST'])]
    public function deletePremium(int $id, Request $request, PremiumProxyRepository $proxies): Response
    {
        if (!$this->isCsrfTokenValid('proxies_delete', $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirectToRoute('proxies_dashboard');
        }

        $proxy = $proxies->find($id);
        if ($proxy === null) {
            throw new NotFoundHttpException('Premium proxy not found.');
        }

        $proxies->remove($proxy, true);
        $this->addFlash('success', 'Premium proxy deleted.');

        return $this->redirectToRoute('proxies_dashboard');
    }
}
