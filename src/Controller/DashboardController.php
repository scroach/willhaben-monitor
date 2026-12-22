<?php

namespace App\Controller;

use App\Entity\Listing;
use App\Entity\ListingSource;
use App\Entity\ListingType;
use App\Message\FetchAllListingsMessage;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

class DashboardController extends AbstractController
{
    #[Route('/', name: 'dashboard')]
    public function index(): Response
    {
        return $this->redirectToRoute('dashboard_house');
    }

    #[Route('/houses', name: 'dashboard_house')]
    public function houses(EntityManagerInterface $em, Request $request): Response
    {
        return $this->renderDashboard(ListingType::HOUSE, $em, $request);
    }

    #[Route('/land', name: 'dashboard_land')]
    public function land(EntityManagerInterface $em, Request $request): Response
    {
        return $this->renderDashboard(ListingType::LAND, $em, $request);
    }

    private function renderDashboard(ListingType $type, EntityManagerInterface $em, Request $request): Response
    {
        $form = $this->createFormBuilder()
            ->add('willhabenId', TextType::class, ['attr' => ['class' => 'form-control', 'placeholder' => 'Willhaben / ImmoScout24 ID']])
            ->add('submit', SubmitType::class, ['label' => 'Go', 'attr' => ['class' => 'btn btn-primary']])
            ->getForm();
        $form->handleRequest($request);
        if($form->isSubmitted() && $form->isValid()){
            $data = $form->getData();
            $id = trim((string) $data['willhabenId']);
            $repository = $em->getRepository(Listing::class);

            $listing = preg_match('/^[0-9a-f]{24}$/i', $id)
                ? $repository->findOneBy(['immoscoutId' => $id], ['lastSeen' => 'DESC'])
                : $repository->findOneBy(['willhabenId' => (int) $id], ['lastSeen' => 'DESC']);

            if($listing) {
                return $this->redirectToRoute('details', ['id' => $listing->getId()]);
            } else {
                $this->addFlash('danger', 'no listing found');
            }
        }

        $totalCount = (int) $em
            ->getRepository(Listing::class)->createQueryBuilder('l')
            ->select('count(l.id)')
            ->andWhere('l.type = :type')
            ->setParameter('type', $type->value)
            ->getQuery()->getSingleScalarResult();
        $activeLastMonth = $em
            ->getRepository(Listing::class)->createQueryBuilder('l')
            ->select('count(l.id)')
            ->andWhere('l.type = :type')
            ->andWhere('l.lastSeen > :month')
            ->setParameter('type', $type->value)
            ->setParameter('month', new \DateTime('-1 month'))
            ->getQuery()->getSingleScalarResult();
        $soldLastMonth = $em
            ->getRepository(Listing::class)->createQueryBuilder('l')
            ->select('count(l.id)')
            ->andWhere('l.type = :type')
            ->andWhere('l.lastSeen > :month and l.lastSeen < :week')
            ->setParameter('type', $type->value)
            ->setParameter('month', new \DateTime('-1 month'))
            ->setParameter('week', new \DateTime('-1 week'))
            ->getQuery()->getSingleScalarResult();

        return $this->render('dashboard.twig', [
            'typeValue' => $type->value,
            'typeLabel' => $type->pluralLabel(),
            'totalCount' => $totalCount,
            'activeLastMonth' => $activeLastMonth,
            'soldLastMonth' => $soldLastMonth,
            'form' => $form->createView(),
        ]);
    }

    #[Route('/starred', name: 'starred')]
    public function starred(EntityManagerInterface $em): Response
    {
        return $this->render('listings.twig', [
            'listings' => $em->getRepository(Listing::class)->findBy(
                ['isStarred' => true],
                ['firstSeen' => 'DESC'],
            ),
        ]);
    }

    #[Route('/dispatch', name: 'dispatch', methods: ['POST'])]
    public function dispatch(MessageBusInterface $bus, EntityManagerInterface $em, Request $request): Response
    {
        $type = $request->request->getString('type', $request->query->getString('type', ''));
        if (!$this->isCsrfTokenValid('dispatch', $request->request->getString('_token'))) {
            $this->addFlash('danger', 'Invalid CSRF token.');

            return $this->redirectToRoute($this->dashboardRouteFor($type));
        }

        $bus->dispatch(new FetchAllListingsMessage(ListingSource::WILLHABEN));
        $bus->dispatch(new FetchAllListingsMessage(ListingSource::IMMOBILIENSCOUT24));
        $em->flush();

        return $this->redirectToRoute($this->dashboardRouteFor($type));
    }

    private function dashboardRouteFor(string $type): string
    {
        return ListingType::tryFrom($type) === ListingType::LAND ? 'dashboard_land' : 'dashboard_house';
    }

    #[Route('/update-aggregated-data', name: 'updateaggregateddata')]
    public function updateAggregatedData(EntityManagerInterface $em): Response
    {
        $listings = $em->getRepository(Listing::class)->findBy(['city' => null], [], 100);
        array_walk($listings, fn(Listing $listing) => $listing->updateAggregatedDataFull());
        $em->flush();

        return $this->json(['count' => count($listings)]);
    }

    #[Route('/render-listing-rows', name: 'render_listing_rows')]
    public function renderListingRows(Request $request, EntityManagerInterface $em, Packages $assetManager): Response
    {
        $draw = $request->query->getInt('draw', 1);
        $start = $request->query->getInt('start', 0);
        $length = $request->query->getInt('length', 10);
        $type = ListingType::tryFrom($request->query->getString('type', ''));

        // Get search term from DataTables AJAX request
        $searchArray = $request->query->all('search');
        $searchValue = $searchArray['value'] ?? '';

        $orderArray = $request->query->all('order');
        $columnsArray = $request->query->all('columns');

        $qb = $em
            ->getRepository(Listing::class)->createQueryBuilder('l')
            ->select('l')
            ->setFirstResult($start)
            ->setMaxResults($length);

        if ($type !== null) {
            $qb->andWhere('l.type = :type')
                ->setParameter('type', $type->value);
        }

        if (!empty($searchValue)) {
            $qb->andWhere('l.title LIKE :search')
                ->setParameter('search', '%'.$searchValue.'%');
        }


        // 4. Handle Dynamic Ordering
        if (!empty($orderArray)) {
            foreach ($orderArray as $col) {
                $columnIndex = (int) $col['column']; // Index of the sorted column
                $sortDirection = $col['dir'] === 'desc' ? 'DESC' : 'ASC';
                // Map DataTables column configuration 'data' key to entity properties
                $sortColumnName = $columnsArray[$columnIndex]['data'] ?? null;

                // Whitelist valid columns to prevent DQL injection
                $allowedSortColumns = [
                    'id' => 'l.id',
                    'title' => 'l.title',
                    'source' => 'l.source',
                    'firstSeen' => 'l.firstSeen',
                    'lastSeen' => 'l.lastSeen',
                    'price' => 'l.priceCurrent',
                    'area' => 'l.area',
                ];
                //TODO order by sale reduction is not working


                if (array_key_exists($sortColumnName, $allowedSortColumns)) {
                    $qb->addOrderBy($allowedSortColumns[$sortColumnName], $sortDirection);
                }
            }

            $qb->addOrderBy('l.id', 'DESC');
        } else {
            $qb->orderBy('l.firstSeen', 'DESC')->addOrderBy('l.id', 'DESC');
        }


        $paginator = new Paginator($qb, fetchJoinCollection: true);
        // Total count without pagination limits
        $totalRecords = count($paginator);

        $data = [];
        /** @var Listing $listing */
        foreach ($paginator as $listing) {
            $url = $this->generateUrl('details', ['id' => $listing->getId()]);
            $titleImage = (string) $listing->getTitleImage();
            $imgUrl = str_starts_with($titleImage, 'http')
                ? $titleImage
                : $assetManager->getUrl($listing->getImageDirectory().$titleImage);

            $title = <<<HTML
                <a href="$url">{$listing->getTitle()}</a>
                HTML;
            $img = <<<HTML
                <img alt="{$listing->getTitleImage()}" src="{$imgUrl}" style="max-width: 100px" loading="lazy" />
                HTML;

            $data[] = [
                'id' => $listing->getId(),
                'title' => $title,
                'source' => $listing->getSourceLabel(),
                'area' => $listing->getArea(),
                'price' => $listing->getPriceCurrent(),
                'sale' => $listing->getSaleReduction(),
                'pricePerArea' => $listing->getPriceCurrentPerSqm(),
                'pricePerAreaMax' => $listing->getPriceCurrentPerSqm(),
                'pricePerAreaMin' => $listing->getPriceCurrentPerSqm(),
                'priceMax' => $listing->getPriceMax(),
                'priceMin' => $listing->getPriceMin(),
                'firstSeen' => $listing->getFirstSeen()->format('d.m.Y H:i:s'),
                'lastSeen' => $listing->getLastSeen()->format('d.m.Y H:i:s'),
                'ageInWeeks' => $listing->getAgeInWeeks(),
                'pics' => $img,
            ];
        }

        $countQb = $em->getRepository(Listing::class)->createQueryBuilder('l')->select('count(l.id)');
        if ($type !== null) {
            $countQb->andWhere('l.type = :type')->setParameter('type', $type->value);
        }
        $recordsTotal = (int) $countQb->getQuery()->getSingleScalarResult();

        return new JsonResponse([
            'draw' => $draw,
            'recordsTotal' => $recordsTotal,
            'recordsFiltered' => $totalRecords,
            'data' => $data,
        ]);
    }
}
