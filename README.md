# wariguai/wariguai-php

Bibliothèque officielle **Wariguai** pour **PHP 7.4+** et **Laravel** (aucune dépendance externe, extension `curl` uniquement).  
API officielle : `https://api.wariguai.com/api/v1` · Documentation : https://developpeur.wariguai.com/docs#sdk

## Installation

```bash
composer require wariguai/wariguai-php
```
*(Ou téléchargez le fichier unique `Wariguai.php` depuis https://developpeur.wariguai.com/sdk/Wariguai.php)*

## Payin (Encaissement)

```php
<?php
$wariguai = new Wariguai\Client(getenv('WARIGUAI_SECRET_KEY'));

$paiement = $wariguai->createPayment([
    'amount' => 5000,
    'reference' => 'CMD-1001',
    'return_url' => 'https://maboutique.bf/merci',
]);
header('Location: ' . $paiement['checkout_url']);
```

## Payout (Retrait / Versement sortant)

```php
<?php
$retrait = $wariguai->createPayout([
    'channel' => 'ORANGE_MONEY',
    'number' => '76123456',
    'amount' => 25000,
    'reference' => 'VERSEMENT-01',
], 'vers-01');
```

## API SMS & Webhooks

```php
<?php
// Envoyer un SMS (numéro au format international +indicatif obligatoire)
$wariguai->sendSms(['to' => '+22670123456', 'message' => 'Votre commande est confirmee.']);

// Vérifier un webhook signé
$evt = Wariguai\Webhook::verify(
    file_get_contents('php://input'),
    $_SERVER['HTTP_WARIGUAI_SIGNATURE'] ?? '',
    getenv('WARIGUAI_WEBHOOK_SECRET')
);
```
