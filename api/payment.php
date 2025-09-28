<?php
session_start();
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Método não permitido']);
    exit;
}

sleep(2);

$amount = isset($_POST['amount']) ? floatval(str_replace(',', '.', $_POST['amount'])) : 0;
$cpf = isset($_POST['cpf']) ? preg_replace('/\D/', '', $_POST['cpf']) : '';

if ($amount <= 0 || strlen($cpf) !== 11) {
    http_response_code(400);
    echo json_encode(['error' => 'Dados inválidos']);
    exit;
}

require_once __DIR__ . '/../conexao.php';
require_once __DIR__ . '/../classes/DigitoPay.php';
require_once __DIR__ . '/../classes/GatewayProprio.php';
$p12Path = __DIR__ . '/../certificates/homologacao-601010-raspadinha.p12';

try {

    // Verificar autenticação do usuário
    if (!isset($_SESSION['usuario_id'])) {
        throw new Exception('Usuário não autenticado.');
    }

    $usuario_id = $_SESSION['usuario_id'];

    // Buscar dados do usuário
    $stmt = $pdo->prepare("SELECT nome, email FROM usuarios WHERE id = :id LIMIT 1");
    $stmt->bindParam(':id', $usuario_id, PDO::PARAM_INT);
    $stmt->execute();
    $usuario = $stmt->fetch();

    if (!$usuario) {
        throw new Exception('Usuário não encontrado.');
    }

    // Configurar URLs base
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $host = $_SERVER['HTTP_HOST'];
    $base = $protocol . $host;

    $external_id = uniqid();
    $idempotencyKey = uniqid() . '-' . time();


    // --- ler credenciais da tabela digitopay (você vai colocar as creds do Efibank aqui) ---
    $stmt = $pdo->query("SELECT url, client_id as ci, client_secret cs FROM digitopay LIMIT 1");
    $cfg = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$cfg) {
        throw new Exception('Credenciais Efibank (na tabela digitopay) não encontradas.');
    }

    $ci = $cfg['ci'];
    $cs = $cfg['cs'];
    $url = $cfg['url'];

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
        CURLOPT_SSLCERT => $p12Path,
        CURLOPT_SSLCERTPASSWD => $p12Pass,
        CURLOPT_SSLCERTTYPE => 'P12',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($ch);

    if ($response === false) {
        throw new \RuntimeException('Curl error: ' . curl_error($ch));
    }
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $authData = json_decode($response, true);

    if (!isset($authData['access_token'])) {
        throw new Exception('Falha ao obter access_token da PIXUP.');
    }

    $accessToken = $authData['access_token'];
    $callbackUrl = $base . '/callback/efibank.php';
    $pixKey = '66731c40-7e80-4917-a222-ff53827d15ef';
    $expiracao = 3600;
    $solicitacao = "Pagamento Pedido {$external_id}";
    $nome = $usuario['nome'];
    $valorOriginal = number_format((float)$amount, 2, '.', '');

    $body = [
        'calendario' => ['expiracao' => (int)$expiracao],
        'devedor' => ['cpf' => preg_replace('/\D/', '', $cpf), 'nome' => $nome],
        'valor' => ['original' => $valorOriginal],
        'chave' => $pixKey,
        'solicitacaoPagador' => $solicitacao
    ];

    $json = json_encode($body, JSON_UNESCAPED_UNICODE);
    $hash = generate_id_from_cpf_uuid($cpf, $external_id);
    $cobUrl = rtrim($url, '/') . "/v2/cob/" . $hash;
    $p12Password = '';

    $ch = curl_init($cobUrl);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'PUT',
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer $accessToken",
            "Content-Type: application/json",
            "Accept: application/json"
        ],
        CURLOPT_SSLCERT => $p12Path,
        CURLOPT_SSLCERTTYPE => 'P12',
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

    $respData = json_decode($response, true);
    $qrcode = $respData['pixCopiaECola'] ?? null;

    if ($httpCode <= 200 && $httpCode > 300) {
        // var_dump($respData);
        throw new RuntimeException("Falha ao criar cob: HTTP $httpCode - $response");
    }

    // Salvar no banco com transação
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            INSERT INTO depositos (transactionId, user_id, nome, cpf, valor, status, qrcode, gateway, idempotency_key)
            VALUES (:transactionId, :user_id, :nome, :cpf, :valor, 'PENDING', :qrcode, 'digitopay', :idempotency_key)
        ");
        $stmt->execute([
            ':transactionId' => $hash,
            ':user_id' => $usuario_id,
            ':nome' => $usuario['nome'],
            ':cpf' => $cpf,
            ':valor' => $amount,
            ':qrcode' => $qrcode,
            ':idempotency_key' => $idempotencyKey
        ]);
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        throw new Exception('Erro ao gravar depósito no banco: ' . $e->getMessage());
    }

    $_SESSION['transactionId'] = $external_id;

    echo json_encode([
        'qrcode' => $qrcode,
        'gateway' => 'digitopay'
    ]);
    exit();
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}


function generate_id_from_cpf_uuid(string $cpf, string $uuid, int $min = 26, int $max = 35): string
{
    // normaliza
    $cpf_only = preg_replace('/\D+/', '', $cpf);
    $uuid_only = str_replace('-', '', $uuid);

    $base = $cpf_only . $uuid_only;

    // se já está no intervalo, apenas limpa para base62 (retira caracteres não alnum)
    if (strlen($base) >= $min && strlen($base) <= $max) {
        // transforma para alfanumérico seguro (remove possíveis non-alnum)
        return preg_replace('/[^a-zA-Z0-9]/', '', $base);
    }

    // se curto -> pad com hex aleatório
    if (strlen($base) < $min) {
        $needed = $min - strlen($base);
        // gera hex aleatório e corta
        $pad = substr(bin2hex(random_bytes(ceil($needed / 2))), 0, $needed);
        return preg_replace('/[^a-zA-Z0-9]/', '', $base . $pad);
    }
    $raw = hash('sha256', $base, true);

    $b62 = base62_encode($raw);
    // garante tamanho máximo
    return substr($b62, 0, $max);
}

?>