<?php
/**
 * Bibliothèque officielle Wariguai pour PHP (7.4 ou plus récent, extension cURL). Aucune dépendance.
 * Documentation : https://developpeur.wariguai.com/docs#sdk
 *
 *   require __DIR__ . '/Wariguai.php';
 *   $wariguai = new Wariguai\Client(getenv('WARIGUAI_SECRET_KEY'));
 *
 *   $paiement = $wariguai->createPayment(['amount' => 5000, 'reference' => 'CMD-1001', 'return_url' => 'https://monsite.bf/merci']);
 *   header('Location: ' . $paiement['checkout_url']);
 *
 *   $evenement = Wariguai\Webhook::verify(file_get_contents('php://input'), $_SERVER['HTTP_WARIGUAI_SIGNATURE'] ?? '', getenv('WARIGUAI_WEBHOOK_SECRET'));
 *   if ($evenement['type'] === 'payment.succeeded') { … commande payée … }
 */

namespace Wariguai;

class WariguaiException extends \Exception
{
    /** @var int code HTTP (0 = pas de réponse) */
    public $status;
    /** @var string ex. invalid_amount, invalid_api_key, invalid_signature */
    public $errorCode;
    /** @var mixed */
    public $raw;

    public function __construct(string $message, int $status = 0, string $errorCode = 'network_error', $raw = null)
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->errorCode = $errorCode;
        $this->raw = $raw;
    }
}

class Client
{
    const VERSION = '1.3.0';
    const DEFAULT_BASE_URL = 'https://api.wariguai.com/api/v1';

    /** @var string */
    private $secretKey;
    /** @var string */
    private $baseUrl;
    /** @var int */
    private $timeout;
    /** @var string test ou live */
    public $mode;

    public function __construct(string $secretKey, array $options = [])
    {
        if (!preg_match('/^sk_(test|live)_[0-9A-Za-z]{32}$/', $secretKey)) {
            throw new \InvalidArgumentException('Clé secrète Wariguai manquante ou invalide : utilise sk_test_… ou sk_live_…');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('L\'extension PHP cURL est nécessaire');
        }
        $this->secretKey = $secretKey;
        $this->mode = strpos($secretKey, 'sk_live_') === 0 ? 'live' : 'test';
        $this->baseUrl = rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/');
        $this->timeout = (int) ($options['timeout'] ?? 20);
    }

    // ───── Paiements ─────

    /** Crée un paiement. Renvoie le paiement (checkout_url, status…). */
    public function createPayment(array $params, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/payments', $params, $idempotencyKey);
    }

    public function getPayment(string $paymentId): array
    {
        return $this->request('GET', '/payments/' . rawurlencode($paymentId));
    }

    public function listPayments(array $query = []): array
    {
        return $this->request('GET', '/payments' . ($query ? '?' . http_build_query($query) : ''));
    }

    public function cancelPayment(string $paymentId): array
    {
        return $this->request('POST', '/payments/' . rawurlencode($paymentId) . '/cancel');
    }

    /** Mode test seulement : 'succeeded' ou 'failed'. */
    public function simulatePayment(string $paymentId, string $outcome = 'succeeded'): array
    {
        return $this->request('POST', '/payments/' . rawurlencode($paymentId) . '/simulate', ['outcome' => $outcome]);
    }

    /** true si le paiement est réussi (à appeler sur votre page de retour). */
    public function isPaid(string $paymentId): bool
    {
        return ($this->getPayment($paymentId)['status'] ?? '') === 'succeeded';
    }

    // ───── Retraits (Payout), solde, moyens de paiement ─────

    public function createPayout(array $params, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/payouts', $params, $idempotencyKey);
    }

    public function getPayout(string $payoutId): array
    {
        return $this->request('GET', '/payouts/' . rawurlencode($payoutId));
    }

    public function listPayouts(array $query = []): array
    {
        return $this->request('GET', '/payouts' . ($query ? '?' . http_build_query($query) : ''));
    }

    // ───── Liens de paiement ─────

    public function createLink(array $params): array
    {
        return $this->request('POST', '/links', $params);
    }

    public function getLink(string $linkId): array
    {
        return $this->request('GET', '/links/' . rawurlencode($linkId));
    }

    public function listLinks(array $query = []): array
    {
        return $this->request('GET', '/links' . ($query ? '?' . http_build_query($query) : ''));
    }

    public function disableLink(string $linkId): array
    {
        return $this->request('POST', '/links/' . rawurlencode($linkId) . '/disable');
    }

    public function enableLink(string $linkId): array
    {
        return $this->request('POST', '/links/' . rawurlencode($linkId) . '/enable');
    }

    // ───── API SMS (numéro au format international +indicatif obligatoire) ─────

    public function sendSms(array $params, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/sms', $params, $idempotencyKey);
    }

    public function getSms(string $smsId): array
    {
        return $this->request('GET', '/sms/' . rawurlencode($smsId));
    }

    public function listSms(array $query = []): array
    {
        return $this->request('GET', '/sms' . ($query ? '?' . http_build_query($query) : ''));
    }

    public function getSmsBalance(): array
    {
        return $this->request('GET', '/sms/balance');
    }

    public function getBalance(): array
    {
        return $this->request('GET', '/balance');
    }

    public function getChannels(): array
    {
        return $this->request('GET', '/channels');
    }

    // ───── Requête HTTP ─────

    public function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        // Une même clé d'idempotence pour l'essai et le nouvel essai : jamais deux paiements.
        $key = $method === 'POST' ? ($idempotencyKey ?: bin2hex(random_bytes(16))) : null;
        $lastError = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $headers = [
                'Authorization: Bearer ' . $this->secretKey,
                'Accept: application/json',
                'User-Agent: wariguai-php/' . self::VERSION,
            ];
            if ($key) {
                $headers[] = 'Idempotency-Key: ' . $key;
            }
            $ch = curl_init($this->baseUrl . $path);
            $opts = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
            ];
            if ($method === 'POST') {
                $headers[] = 'Content-Type: application/json';
                $opts[CURLOPT_POSTFIELDS] = $body === null ? '{}' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $opts[CURLOPT_HTTPHEADER] = $headers;
            curl_setopt_array($ch, $opts);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false) {
                $lastError = new WariguaiException('Wariguai injoignable : ' . $curlError);
                if ($attempt < 2) {
                    usleep(800000);
                }
                continue;
            }
            $data = json_decode($response, true);
            if ($status >= 200 && $status < 300) {
                return is_array($data) ? $data : [];
            }
            $err = is_array($data) && isset($data['error']) && is_array($data['error']) ? $data['error'] : [];
            $lastError = new WariguaiException($err['message'] ?? ('Erreur Wariguai ' . $status), $status, $err['code'] ?? 'api_error', $data);
            if ($status < 500 || $attempt === 2) {
                throw $lastError;
            }
            usleep(800000);
        }
        throw $lastError;
    }
}

class Webhook
{
    /**
     * Vérifie un webhook et renvoie l'événement (tableau). Lève une WariguaiException si la signature est fausse.
     *
     * @param string $payload         corps BRUT : file_get_contents('php://input')
     * @param string $signatureHeader $_SERVER['HTTP_WARIGUAI_SIGNATURE']
     * @param string $secret          secret du webhook de l'application (whsec_…)
     */
    public static function verify(string $payload, string $signatureHeader, string $secret, int $toleranceSeconds = 300): array
    {
        if ($secret === '') {
            throw new WariguaiException('Secret du webhook manquant (whsec_…)', 0, 'missing_secret');
        }
        $parts = [];
        foreach (explode(',', $signatureHeader) as $item) {
            $pos = strpos($item, '=');
            if ($pos > 0) {
                $parts[trim(substr($item, 0, $pos))] = trim(substr($item, $pos + 1));
            }
        }
        $timestamp = (int) ($parts['t'] ?? 0);
        if (!$timestamp || empty($parts['v1'])) {
            throw new WariguaiException('En-tête Wariguai-Signature absent ou mal formé', 400, 'invalid_signature');
        }
        if (abs(time() - $timestamp) > $toleranceSeconds) {
            throw new WariguaiException('Webhook trop ancien (horodatage dépassé)', 400, 'timestamp_too_old');
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        if (!hash_equals($expected, $parts['v1'])) {
            throw new WariguaiException('Signature du webhook invalide', 400, 'invalid_signature');
        }
        $event = json_decode($payload, true);
        if (!is_array($event)) {
            throw new WariguaiException('Corps du webhook illisible', 400, 'invalid_payload');
        }
        return $event;
    }
}
