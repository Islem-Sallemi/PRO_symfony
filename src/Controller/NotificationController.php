<?php

namespace App\Controller;

use App\Repository\NotificationRepository;
use App\Repository\ProduitRepository;
use App\Repository\UserRepository;
use App\Service\ExpirationNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Component\Asset\Packages;

class NotificationController extends AbstractController
{
    private ExpirationNotificationService $expirationService;
    private UserRepository $userRepository;
    private EntityManagerInterface $em;

    public function __construct(ExpirationNotificationService $expirationService, UserRepository $userRepository, EntityManagerInterface $em)
    {
        $this->expirationService = $expirationService;
        $this->userRepository = $userRepository;
        $this->em = $em;
    }

    #[Route('/notifications/mark-all-read', name: 'app_notifications_mark_all_read', methods: ['POST'])]
    public function markAllRead(Request $request, NotificationRepository $notificationRepository): Response
    {
        $session = $request->getSession();
        if ($session) {
            $session->set('notifications_marked_read_at', (new \DateTime())->format('c'));
        }

        $user = $this->getUser();
        if ($user) {
            // mark DB notifications for this user as read
            try {
                $notificationRepository->markAllReadForUser($user);
            } catch (\Throwable $e) {
                // ignore DB errors for now
            }
        }

        return new JsonResponse(['success' => true]);
    }

    #[Route('/notifications', name: 'notification_index', methods: ['GET'])]
    public function index(Request $request, NotificationRepository $notificationRepository, ProduitRepository $produitRepository): Response
    {
        // ensure expiration-based notifications exist for the current users
        $this->expirationService->createDbNotificationsForExpiringProducts(
            $this->em,
            $this->userRepository,
            $notificationRepository,
            7
        );

        $search = trim((string) $request->query->get('search', ''));
        if ($search !== '') {
            // use repository helper if exists
            if (method_exists($notificationRepository, 'findByMessageLike')) {
                $notifications = $notificationRepository->findByMessageLike($search);
            } else {
                $all = $notificationRepository->findAll();
                $notifications = array_filter($all, fn($n) => stripos($n->getMessage(), $search) !== false);
            }
        } else {
            $notifications = $notificationRepository->findAll();
        }

        $unreadCount = count(array_filter($notifications, fn($n) => !$n->getIsRead()));

        $dateLimite = new \DateTime('+30 days');
        $expiringProducts = $produitRepository->createQueryBuilder('p')
            ->where('p.dateExpiration <= :date')
            ->setParameter('date', $dateLimite)
            ->orderBy('p.dateExpiration', 'ASC')
            ->getQuery()
            ->getResult();

        return $this->render('notification/index.html.twig', [
            'notifications' => $notifications,
            'unreadCount' => $unreadCount,
            'expiringProducts' => $expiringProducts,
            'search' => $search,
        ]);
    }

    #[Route('/notifications/{id}/mark-as-read', name: 'notification_mark_as_read', methods: ['POST'])]
    public function markAsRead(int $id, NotificationRepository $notificationRepository, EntityManagerInterface $em): Response
    {
        $notification = $notificationRepository->find($id);

        if (!$notification) {
            throw $this->createNotFoundException('Notification not found');
        }

        $notification->setIsRead(true);
        $em->persist($notification);
        $em->flush();

        $this->addFlash('success', 'Notification marquée comme lue');

        return $this->redirectToRoute('notification_index');
    }

    #[Route('/notifications/{id}/delete', name: 'notification_delete', methods: ['POST'])]
    public function delete(int $id, NotificationRepository $notificationRepository, EntityManagerInterface $em): Response
    {
        $notification = $notificationRepository->find($id);

        if (!$notification) {
            throw $this->createNotFoundException('Notification not found');
        }

        // optional: restrict deletion to owner or admins
        $user = $this->getUser();
        if ($notification->getUser() && $user && $notification->getUser() !== $user) {
            $this->addFlash('warning', 'Vous ne pouvez pas supprimer cette notification.');
            return $this->redirectToRoute('notification_index');
        }

        $em->remove($notification);
        $em->flush();

        $this->addFlash('success', 'Notification supprimée');

        return $this->redirectToRoute('notification_index');
    }

    #[Route('/notifications/api/latest', name: 'app_notifications_api_latest', methods: ['GET'])]
    public function latestApi(ProduitRepository $produitRepository, Packages $packages): JsonResponse
    {
        $dateLimite = new \DateTime('+30 days');
        $expiring = $produitRepository->createQueryBuilder('p')
            ->where('p.dateExpiration <= :date')
            ->setParameter('date', $dateLimite)
            ->orderBy('p.dateExpiration', 'ASC')
            ->getQuery()
            ->getResult();

        $data = array_map(function($p) use ($packages) {
            $img = $p->getImage();
            $imgUrl = $img ? $packages->getUrl($img) : $packages->getUrl('images/placeholder.png');
            $date = $p->getDateExpiration() ? $p->getDateExpiration()->format('Y-m-d') : null;
            return [
                'id' => $p->getId(),
                'nom' => $p->getNom(),
                'dateExpiration' => $date,
                'dateExpire' => $date,
                'image' => $imgUrl,
            ];
        }, $expiring);

        return new JsonResponse(['count' => count($data), 'items' => $data]);
    }

    #[Route('/notifications/api/user-latest', name: 'app_notifications_api_user_latest', methods: ['GET'])]
    public function latestUserApi(NotificationRepository $notificationRepository): JsonResponse
    {
        $user = $this->getUser();

        if ($user) {
            $notifications = $notificationRepository->findBy(['user' => $user], ['createdAt' => 'DESC'], 10);
        } else {
            // Fallback: return latest notifications globally when no user is available
            $notifications = $notificationRepository->findBy([], ['createdAt' => 'DESC'], 10);
        }

        $data = array_map(function($n) {
            return [
                'id' => $n->getId(),
                'message' => $n->getMessage(),
                'createdAt' => $n->getCreatedAt() ? $n->getCreatedAt()->format('c') : null,
                'isRead' => (bool) $n->getIsRead(),
            ];
        }, $notifications);

        return new JsonResponse(['count' => count($data), 'items' => $data]);
    }
}
