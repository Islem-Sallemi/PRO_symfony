<?php

namespace App\Controller;

use App\Entity\Produit;
use App\Form\Produit1Type;
use App\Repository\ProduitRepository;
use App\Repository\CategorieRepository;
use App\Service\ExpirationNotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Filesystem\Filesystem;

#[Route('/admin/produit')]
final class ProduitController extends AbstractController
{
    #[Route(name: 'app_produit_index', methods: ['GET'])]
    public function index(Request $request, ProduitRepository $produitRepository, CategorieRepository $categorieRepository, ExpirationNotificationService $expirationService): Response
    {
        $search = $request->query->get('search', '');
        $categorie = $request->query->get('categorie', '');
        $sortBy = $request->query->get('sortBy', 'createdAt');
        $sortOrder = $request->query->get('sortOrder', 'DESC');

        $produits = $produitRepository->findByFilters($search, $categorie, $sortBy, $sortOrder);
        $categories = $categorieRepository->findAll();
        // produits qui expirent dans une semaine (paramétrable)
        $expiring = $expirationService->getExpiringProducts();

        return $this->render('produit/sneat_index.html.twig', [
            'produits' => $produits,
            'categories' => $categories,
            'search' => $search,
            'categorie' => $categorie,
            'sortBy' => $sortBy,
            'sortOrder' => $sortOrder,
            'expiring' => $expiring,
        ]);
    }

    #[Route('/new', name: 'app_produit_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger): Response
    {
        $produit = new Produit();
        $form = $this->createForm(Produit1Type::class, $produit);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Validation PHP des données
            $validationErrors = $this->validateProduit($produit, $form);
            if (!empty($validationErrors)) {
                foreach ($validationErrors as $error) {
                    $this->addFlash('error', $error);
                }
                return $this->render('produit/sneat_new.html.twig', [
                    'produit' => $produit,
                    'form' => $form,
                ]);
            }

            // Ajout automatique de la description avec Gemini si vide
            // Suppression de l'appel Gemini

            $imageFile = $form->get('image')->getData();
            
            if ($imageFile) {
                $imageValidationErrors = $this->validateImageFile($imageFile);
                if (!empty($imageValidationErrors)) {
                    foreach ($imageValidationErrors as $error) {
                        $this->addFlash('error', $error);
                    }
                    return $this->render('produit/sneat_new.html.twig', [
                        'produit' => $produit,
                        'form' => $form,
                    ]);
                }

                $originalFilename = pathinfo($imageFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename . '-' . uniqid() . '.' . $imageFile->guessExtension();

                try {
                    $imageFile->move(
                        $this->getParameter('kernel.project_dir') . '/public/uploads/images',
                        $newFilename
                    );
                    $produit->setImage($newFilename);
                } catch (\Exception $e) {
                    $this->addFlash('error', 'Erreur lors de l\'upload de l\'image');
                    return $this->render('produit/sneat_new.html.twig', [
                        'produit' => $produit,
                        'form' => $form,
                    ]);
                }
            }

            $produit->setCreatedAt(new \DateTime());
            $entityManager->persist($produit);
            $entityManager->flush();

            $this->addFlash('success', 'Produit créé avec succès!');
            return $this->redirectToRoute('app_produit_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('produit/sneat_new.html.twig', [
            'produit' => $produit,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_produit_show', methods: ['GET'])]
    public function show(int $id, ProduitRepository $produitRepository, ExpirationNotificationService $expirationService): Response
    {
        $produit = $produitRepository->find($id);
        
        if (!$produit) {
            $this->addFlash('error', 'Le produit demandé n\'existe pas.');
            return $this->redirectToRoute('app_produit_index');
        }
        
        $expiring = $expirationService->getExpiringProducts();
        return $this->render('produit/sneat_show.html.twig', [
            'produit' => $produit,
            'expiring' => $expiring,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_produit_edit', methods: ['GET', 'POST'])]
    public function edit(int $id, Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger, ProduitRepository $produitRepository): Response
    {
        $produit = $produitRepository->find($id);
        if (!$produit) {
            $this->addFlash('error', 'Le produit demandé n\'existe pas.');
            return $this->redirectToRoute('app_produit_index');
        }
        // Sauvegarde l'ancien statut AVANT handleRequest
        $oldStatut = $produit->getStatut();
        $form = $this->createForm(Produit1Type::class, $produit);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Validation PHP des données
            $validationErrors = $this->validateProduit($produit, $form);
            if (!empty($validationErrors)) {
                foreach ($validationErrors as $error) {
                    $this->addFlash('error', $error);
                }
                return $this->render('produit/sneat_edit.html.twig', [
                    'produit' => $produit,
                    'form' => $form,
                ]);
            }

            $imageFile = $form->get('image')->getData();
            
            if ($imageFile) {
                $imageValidationErrors = $this->validateImageFile($imageFile);
                if (!empty($imageValidationErrors)) {
                    foreach ($imageValidationErrors as $error) {
                        $this->addFlash('error', $error);
                    }
                    return $this->render('produit/sneat_edit.html.twig', [
                        'produit' => $produit,
                        'form' => $form,
                    ]);
                }


            // Notification si le statut passe à "en promo"
            if ($produit->getStatut() === 'en promo' && $oldStatut !== 'en promo') {
                // Création notification DB pour tous les utilisateurs
                $userRepo = $entityManager->getRepository(\App\Entity\User::class);
                $notifRepo = $entityManager->getRepository(\App\Entity\Notification::class);
                $users = $userRepo->findAll();
                
                // Message riche avec informations du produit
                $nomProduit = htmlspecialchars($produit->getNom(), ENT_QUOTES, 'UTF-8');
                $prixProduit = number_format((float)$produit->getPrix(), 2, ',', ' ');
                $message = '🎉 <strong>' . $nomProduit . '</strong> est maintenant en PROMOTION ! '
                         . 'Prix: <strong>' . $prixProduit . ' TND</strong> | '
                         . 'Stock: <strong>' . $produit->getQuantite() . '</strong> unités disponibles';
                
                foreach ($users as $user) {
                    // Évite les doublons
                    $exists = $notifRepo->findOneBy(['message' => $message, 'user' => $user]);
                    if ($exists) continue;
                    $notif = new \App\Entity\Notification();
                    $notif->setMessage($message);
                    $notif->setCreatedAt(new \DateTime());
                    $notif->setIsRead(false);
                    $notif->setUser($user);
                    $entityManager->persist($notif);
                }
            }
                $originalFilename = pathinfo($imageFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename . '-' . uniqid() . '.' . $imageFile->guessExtension();

                try {
                    $imageFile->move(
                        $this->getParameter('kernel.project_dir') . '/public/uploads/images',
                        $newFilename
                    );
                    $produit->setImage($newFilename);
                } catch (\Exception $e) {
                    $this->addFlash('error', 'Erreur lors de l\'upload de l\'image');
                    return $this->render('produit/sneat_edit.html.twig', [
                        'produit' => $produit,
                        'form' => $form,
                    ]);
                }
            }

            $entityManager->flush();
            $this->addFlash('success', 'Produit modifié avec succès!');
            return $this->redirectToRoute('app_produit_show', ['id' => $produit->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('produit/sneat_edit.html.twig', [
            'produit' => $produit,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_produit_delete', methods: ['POST'])]
    public function delete(int $id, Request $request, EntityManagerInterface $entityManager, ProduitRepository $produitRepository): Response
    {
        $produit = $produitRepository->find($id);
        
        if (!$produit) {
            $this->addFlash('error', 'Le produit demandé n\'existe pas.');
            return $this->redirectToRoute('app_produit_index');
        }
        
        // CSRF token comes from POST parameters
        $token = $request->request->get('_token');
        if ($this->isCsrfTokenValid('delete'.$produit->getId(), $token)) {
            $entityManager->remove($produit);
            $entityManager->flush();
            $this->addFlash('success', 'Produit supprimé avec succès!');
            return $this->redirectToRoute('app_produit_index', [], Response::HTTP_SEE_OTHER);
        }

        // token invalid or missing; go back to edit page with warning
        $this->addFlash('warning', 'Impossible de supprimer le produit (jeton invalide).');
        return $this->redirectToRoute('app_produit_edit', ['id' => $produit->getId()]);
    }

    /**
     * Valide les données du produit en PHP
     */
    private function validateProduit(Produit $produit, $form): array
    {
        $errors = [];

        // Validation du nom
        $nom = $produit->getNom();
        if (empty($nom) || trim($nom) === '') {
            $errors[] = 'Le nom du produit est obligatoire.';
        } elseif (strlen($nom) < 3 || strlen($nom) > 255) {
            $errors[] = 'Le nom du produit doit contenir entre 3 et 255 caractères.';
        }

        // Validation de la description
        $description = $produit->getDescription();
        if (!empty($description)) {
            // Nettoyer la description des espaces inutiles
            $descriptionTrimmed = trim($description);
            
            // Vérifier si c'est seulement des espaces
            if (empty($descriptionTrimmed)) {
                $errors[] = 'La description ne peut pas contenir seulement des espaces.';
            } elseif (strlen($descriptionTrimmed) < 10) {
                $errors[] = 'La description doit contenir au moins 10 caractères.';
            } elseif (strlen($descriptionTrimmed) > 1000) {
                $errors[] = 'La description ne doit pas dépasser 1000 caractères.';
            } else {
                // Vérifier les caractères invalides (caractères alphanumériques, espaces, ponctuation autorisés)
                if (!preg_match('/^[a-zA-Z0-9\s\-\.,àâäéèêëïîôöùûüçœæ\'()]/u', $descriptionTrimmed)) {
                    $errors[] = 'La description contient des caractères non autorisés.';
                }
                // Mettre à jour la description nettoyée
                $produit->setDescription($descriptionTrimmed);
            }
        }

        // Validation du prix
        $prix = $produit->getPrix();
        if ($prix === null || $prix < 0) {
            $errors[] = 'Le prix doit être supérieur à 0.';
        } elseif (!is_numeric($prix)) {
            $errors[] = 'Le prix doit être un nombre.';
        }

        // Validation de la quantité
        $quantite = $produit->getQuantite();
        if ($quantite === null || !is_numeric($quantite) || $quantite < 0) {
            $errors[] = 'La quantité doit être un nombre positif.';
        }

        return $errors;
    }

    /**
     * Valide le fichier image
     */
    private function validateImageFile($imageFile): array
    {
        $errors = [];
        $maxFileSize = 5 * 1024 * 1024; // 5 MB

        if ($imageFile->getSize() > $maxFileSize) {
            $errors[] = 'La taille du fichier image ne doit pas dépasser 5 MB.';
        }

        $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];
        $extension = strtolower($imageFile->guessExtension());
        if (!in_array($extension, $allowedExtensions)) {
            $errors[] = 'Le format d\'image n\'est pas autorisé. Formats acceptés: JPG, PNG, GIF.';
        }

        return $errors;
    }
}

