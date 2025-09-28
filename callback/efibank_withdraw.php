<?php
// webhook_pix.php

// Captura o corpo da requisição
$input = file_get_contents("php://input");

// Decodifica o JSON
$data = json_decode($input, true);

// Log em arquivo (opcional)
file_put_contents("pix_webhook_log.txt", date("c") . " - " . $input . PHP_EOL, FILE_APPEND);

// Configura retorno como JSON
header("Content-Type: application/json");

// Trata os dados recebidos
if (json_last_error() === JSON_ERROR_NONE && !empty($data)) {
    // Exemplo de rotinas conforme o tipo de notificação
    if (isset($data["tipo"]) && $data["tipo"] === "PIX_ENVIADO") {
        // salvarPixEnviado($data);
    }

    if (isset($data["tipo"]) && $data["tipo"] === "PIX_REJEITADO") {
        // salvarPixRejeitado($data);
    }

    if (isset($data["tipo"]) && $data["tipo"] === "DEVOLUCAO") {
        // salvarPixDevolucao($data);
    }

    echo json_encode(["status" => "ok"]);
} else {
    http_response_code(400);
    echo json_encode(["error" => "JSON inválido ou vazio"]);
}
