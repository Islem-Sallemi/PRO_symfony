# notify-expiration.ps1

# Ce script appelle l'API Symfony exposée par ExpirationController
# puis utilise BurntToast pour afficher des notifications Windows.

Import-Module BurntToast

$uri = 'http://localhost/api/notify-expiration'

try {
    $response = Invoke-RestMethod -Uri $uri -UseBasicParsing -ErrorAction Stop
} catch {
    Write-Warning "Impossible d'appeler l'API : $_"
    exit 1
}

if ($response.status -eq 'success' -and $response.produits) {
    foreach ($produit in $response.produits) {
        $date = if ($produit.dateExpiration) { $produit.dateExpiration } elseif ($produit.dateExpire) { $produit.dateExpire } else { '' }
        New-BurntToastNotification -Text "Produit bientôt expiré", "$($produit.nom) expire le $date"
    }
} else {
    Write-Host "Aucun produit à signaler."
}
