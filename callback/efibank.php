<?php
// busca secret da mesma tabela digitopay
require_once __DIR__ . '/../conexao.php';
$stmt = $pdo->query("SELECT client_id as ci, client_secret cs FROM digitopay LIMIT 1");
$cfg = $stmt->fetch(PDO::FETCH_ASSOC);
$secret = $cfg['api_secret'] ?? $cfg['cs'] ?? null;

$raw = file_get_contents('php://input');
$headersign = $_SERVER['HTTP_X_EFIBANK_SIGNATURE'] ?? $_SERVER['HTTP_X_SIGNATURE'] ?? '';

if ($secret) {
    $calc = hash_hmac('sha256', $raw, $secret);
    if (!hash_equals($calc, $headersign)) {
        http_response_code(400);
        echo 'invalid signature';
        exit;
    }
}

$payload = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(400);
    echo 'invalid json';
    exit;
}

// Exemplo: payload contém external_id, status, transactionId
$external_id = $payload['external_id'] ?? null;
$status = $payload['status'] ?? null;
$transactionId = $payload['transactionId'] ?? ($payload['id'] ?? null);

if (!$external_id && !$transactionId) {
    http_response_code(400);
    echo 'missing id';
    exit;
}

// Atualiza status na tabela depositos, com idempotência
try {
    $pdo->beginTransaction();

    // já processado?
    $stmt = $pdo->prepare("SELECT status FROM depositos WHERE idempotency_key = :idemp OR transactionId = :tx LIMIT 1");
    $stmt->execute([':idemp' => $external_id, ':tx' => $transactionId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row && $row['status'] === 'CONFIRMED') {
        // já confirmado — ok, idempotência
        $pdo->commit();
        http_response_code(200);
        echo 'ok';
        exit;
    }

    // mapear status do Efibank para seu schema
    $newStatus = ($status === 'paid' || $status === 'confirmed') ? 'CONFIRMED' : (($status === 'failed') ? 'FAILED' : 'PENDING');

    $stmt = $pdo->prepare("UPDATE depositos SET status = :status, transactionId = :tx WHERE idempotency_key = :idemp OR transactionId = :tx");
    $stmt->execute([':status' => $newStatus, ':tx' => $transactionId, ':idemp' => $external_id]);

    $pdo->commit();
    http_response_code(200);
    echo 'ok';
} catch (Exception $e) {
    $pdo->rollBack();
    http_response_code(500);
    echo 'error';
}
