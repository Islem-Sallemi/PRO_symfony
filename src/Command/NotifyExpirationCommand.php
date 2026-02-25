<?php

namespace App\Command;

use App\Service\ExpirationNotificationService;
use App\Repository\NotificationRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:notify-expiration',
    description: 'Envoie des notifications pour les produits proches de l\'expiration',
)]
class NotifyExpirationCommand extends Command
{
    private ExpirationNotificationService $service;
    private EntityManagerInterface $em;
    private UserRepository $userRepository;
    private NotificationRepository $notificationRepository;

    public function __construct(ExpirationNotificationService $service, EntityManagerInterface $em, UserRepository $userRepository, NotificationRepository $notificationRepository)
    {
        parent::__construct();
        $this->service = $service;
        $this->em = $em;
        $this->userRepository = $userRepository;
        $this->notificationRepository = $notificationRepository;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('Recherche des produits expirant bientôt...');

        $produits = $this->service->getExpiringProducts();

        if (count($produits) === 0) {
            $output->writeln('Aucun produit trouvé.');
            return Command::SUCCESS;
        }

        // envoi d'email
        $this->service->sendEmailNotification($produits);
        $output->writeln('Emails envoyés pour '.count($produits).' produits.');

        // create DB notifications for users
        $created = $this->service->createDbNotificationsForExpiringProducts($this->em, $this->userRepository, $this->notificationRepository, 7);
        $output->writeln(sprintf('Notifications DB créées: %d', $created));

        // si on a implémenté SMS ou WebPush, on peut appeler ici aussi
        // $this->service->sendSMSNotification($produits);

        $output->writeln('Terminé.');
        return Command::SUCCESS;
    }
}
