<?php


class DigitoPay
{
    private $url;
    private $clientId;
    private $clientSecret;
    private $accessToken;
    private $pdo;
    private $p12Path;

    public function __construct($pdo)
    {
        $this->pdo = $pdo;
        $this->loadCredentials();
        $this->p12Path = __DIR__ . '/../certificates/homologacao-601010-raspadinha.p12';
    }

    private function loadCredentials()
    {
        $stmt = $this->pdo->query("SELECT url, client_id, client_secret FROM digitopay LIMIT 1");
        $credentials = $stmt->fetch();

        if (!$credentials) {
            throw new Exception('Credenciais DigitoPay não encontradas.');
        }

        $this->url = rtrim($credentials['url'], '/');
        $this->clientId = $credentials['client_id'];
        $this->clientSecret = $credentials['client_secret'];
    }

    private function authenticate()
    {
        $ci = $this->clientId;
        $cs = $this->clientSecret;
        $url = $this->url;

        $authHeader = base64_encode("$ci:$cs");

        $p12Pass = '';

        $ch = curl_init("$url/oauth/token");

        $body = json_encode(['grant_type' => 'client_credentials']);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Basic $authHeader",
                "Content-Type: application/json",
                "Content-Length: " . strlen($body)
            ],
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_SSLCERT => $this->p12Path,
            CURLOPT_SSLCERTPASSWD => $p12Pass,
            CURLOPT_SSLCERTTYPE => 'P12',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            throw new \RuntimeException('Curl error: ' . curl_error($ch));
        }

        curl_close($ch);

        $authData = json_decode($response, true);

        if (!isset($authData['access_token'])) {
            throw new Exception('Falha ao obter access_token da PIXUP.');
        }

        return $authData['access_token'];
    }


    public function createWithdraw($amount, $cpf, $nome, $pixKey, $pixKeyType, $callbackUrl, $idempotencyKey = null)
    {
        // Autenticar primeiro
        $aurh = $this->authenticate();

        // Gerar idempotency key se não fornecida
        if (!$idempotencyKey) {
            $idempotencyKey = uniqid() . '-' . time();
        }

        $payload = [
            'valor' => number_format($amount, 2, '.', ''),
            'pagador' => [
                'chave' => "66731c40-7e80-4917-a222-ff53827d15ef",
                'infoPagador' => "Pagamento Raspadinha",
            ],
            'favorecido' => [
//                'chave' => $cpf$cpf,
                'chave' => "efipay@sejaefi.com.br",
            ],
        ];

        $ch = curl_init($this->url . '/v2/gn/pix/' . $idempotencyKey);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_SSLCERT => $this->p12Path,
            CURLOPT_SSLCERTTYPE => 'P12',
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer $aurh",
                "Content-Type: application/json",
                "Accept: application/json"
            ]
        ]);

        $response = curl_exec($ch);
        if ($response === false) {
            $err = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            throw new RuntimeException("Curl error: $err (HTTP $code)");
        }

        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);


        if ($httpCode !== 200 && $httpCode !== 201) {
            throw new Exception('Erro ao criar saque DigitoPay: ' . $response);
        }

        $withdrawData = json_decode($response, true);

        return [
            'transactionId' => $withdrawData['id'] ?? null,
            'idempotencyKey' => $idempotencyKey,
            'status' => $withdrawData['status'] ?? 'EM PROCESSAMENTO'
        ];
    }
}