<?php
require_once __DIR__ . '/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$cfg = load_config();
$secret = isset($_GET['secret']) ? (string)$_GET['secret'] : '';
if (empty($cfg['webhook_secret']) || !hash_equals((string)$cfg['webhook_secret'], $secret)) {
    send_json(403, ['ok' => false, 'error' => 'forbidden']);
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    send_json(400, ['ok' => false, 'error' => 'invalid_json']);
}

$eventType = isset($payload['event_type']) ? (string)$payload['event_type'] : '';

try {
    $fsToken = firebase_get_access_token($cfg['firebase_service_account']);
    $projectId = $cfg['firebase_project_id'];

    if ($eventType === 'lead.create' || $eventType === 'lead.update' || $eventType === 'lead_source.update') {
        $phone = normalize_phone(isset($payload['phone']) ? $payload['phone'] : '');
        if (!$phone) {
            send_json(200, ['ok' => true, 'ignored' => 'missing_phone']);
        }

        $existing = fs_get_lead($projectId, $fsToken, $phone);
        $statusObj = isset($payload['status']) && is_array($payload['status']) ? $payload['status'] : [];
        $statusId = isset($statusObj['id']) ? (int)$statusObj['id'] : null;
        $statusName = isset($statusObj['name']) ? (string)$statusObj['name'] : '';

        if ($statusId === 168819) {
            $crmCol = 'matriculado';
        } elseif ($statusId === 169211) {
            $crmCol = 'agendado';
        } elseif ($existing && !empty($existing['crm_column']) && !in_array($existing['crm_column'], ['agendado', 'matriculado'], true)) {
            $crmCol = $existing['crm_column'];
        } elseif ($existing && !empty($existing['crm_column'])) {
            $crmCol = $existing['crm_column'];
        } else {
            $crmCol = 'novo';
        }

        $firstAt = isset($payload['first_interaction_at']) ? $payload['first_interaction_at'] : (isset($existing['first_interaction_at']) ? $existing['first_interaction_at'] : null);
        $respAt = isset($payload['first_response_at']) ? $payload['first_response_at'] : (isset($existing['first_response_at']) ? $existing['first_response_at'] : null);
        $respSec = calc_response_seconds($firstAt, $respAt);

        $firstRespStatus = isset($payload['first_response_status']) ? (string)$payload['first_response_status'] : '';
        $fields = [
            'phone' => $phone,
            'name' => !empty($payload['name']) ? (string)$payload['name'] : (isset($existing['name']) ? $existing['name'] : $phone),
            'source' => map_tintim_source_label(isset($payload['source']) ? $payload['source'] : ''),
            'tintim_status_id' => $statusId,
            'tintim_status_name' => $statusName,
            'first_response_status' => $firstRespStatus,
            'first_interaction_at' => $firstAt,
            'last_interaction_at' => isset($payload['last_interaction_at']) ? $payload['last_interaction_at'] : (isset($existing['last_interaction_at']) ? $existing['last_interaction_at'] : null),
            'first_response_at' => $respAt,
            'sale_amount' => isset($payload['sale_amount']) ? (float)$payload['sale_amount'] : (isset($existing['sale_amount']) ? $existing['sale_amount'] : 0.0),
            'utm_campaign' => isset($payload['utm_campaign']) ? (string)$payload['utm_campaign'] : (isset($existing['utm_campaign']) ? $existing['utm_campaign'] : ''),
            'utm_term' => isset($payload['utm_term']) ? (string)$payload['utm_term'] : (isset($existing['utm_term']) ? $existing['utm_term'] : ''),
            'crm_column' => $crmCol,
            'updated_at' => date('c'),
        ];
        if ($respSec !== null) {
            $fields['first_response_seconds'] = $respSec;
        }
        if (!$existing) {
            $fields['awaiting_reply'] = ($firstRespStatus === 'awaiting');
        }

        fs_upsert_lead($projectId, $fsToken, $phone, $fields);
        send_json(200, ['ok' => true, 'event_type' => $eventType, 'phone' => $phone]);
    }

    if ($eventType === 'message.create') {
        $leadObj = isset($payload['lead']) && is_array($payload['lead']) ? $payload['lead'] : [];
        $phone = normalize_phone(isset($leadObj['phone']) ? $leadObj['phone'] : '');
        if (!$phone) {
            send_json(200, ['ok' => true, 'ignored' => 'missing_phone']);
        }

        $existing = fs_get_lead($projectId, $fsToken, $phone);
        $msgText = isset($payload['message']) ? (string)$payload['message'] : '';
        $fromMe = array_key_exists('from_me', $payload) ? $payload['from_me'] : null;
        $msgId = isset($payload['message_id']) ? (string)$payload['message_id'] : '';
        $statusObj = isset($leadObj['status']) && is_array($leadObj['status']) ? $leadObj['status'] : [];
        $statusId = isset($statusObj['id']) ? (int)$statusObj['id'] : (isset($existing['tintim_status_id']) ? $existing['tintim_status_id'] : null);
        $statusName = isset($statusObj['name']) ? (string)$statusObj['name'] : (isset($existing['tintim_status_name']) ? $existing['tintim_status_name'] : '');

        $crmCol = ($existing && !empty($existing['crm_column'])) ? $existing['crm_column'] : 'novo';
        if ($fromMe === true && $crmCol === 'novo') {
            $crmCol = 'em_atendimento';
        }

        $msgPreview = '[Mídia/Áudio]';
        if ($msgText !== '') {
            $msgPreview = function_exists('mb_substr') ? mb_substr($msgText, 0, 280, 'UTF-8') : substr($msgText, 0, 280);
        }

        $nowIso = date('c');
        $fields = [
            'phone' => $phone,
            'name' => !empty($leadObj['name']) ? (string)$leadObj['name'] : (isset($existing['name']) ? $existing['name'] : $phone),
            'source' => map_tintim_source_label(isset($leadObj['source']) ? $leadObj['source'] : (isset($existing['source']) ? $existing['source'] : '')),
            'tintim_status_id' => $statusId,
            'tintim_status_name' => $statusName,
            'last_message_text' => $msgPreview,
            'last_message_from_me' => $fromMe,
            'last_message_id' => $msgId,
            'last_message_at' => $nowIso,
            'awaiting_reply' => ($fromMe === false),
            'crm_column' => $crmCol,
            'updated_at' => $nowIso,
        ];

        if ($fromMe === false && $msgText !== '') {
            $parsed = parse_modal_message($msgText);
            if (!empty($parsed['modalidade'])) $fields['modalidade'] = $parsed['modalidade'];
            if (!empty($parsed['turno'])) $fields['turno'] = $parsed['turno'];
            if (!empty($parsed['idade'])) $fields['idade'] = $parsed['idade'];
        }

        if ($fromMe === true) {
            if (detect_price_message($msgText)) {
                $fields['price_sent'] = true;
                $fields['price_sent_at'] = $nowIso;
            }
            if (!$existing || empty($existing['first_response_at'])) {
                $fields['first_response_at'] = $nowIso;
                $firstAt = ($existing && !empty($existing['first_interaction_at'])) ? $existing['first_interaction_at'] : (isset($leadObj['first_interaction_at']) ? $leadObj['first_interaction_at'] : null);
                $respSec = calc_response_seconds($firstAt, $nowIso);
                if ($respSec !== null) {
                    $fields['first_response_seconds'] = $respSec;
                }
            }
        }

        fs_upsert_lead($projectId, $fsToken, $phone, $fields);
        send_json(200, ['ok' => true, 'event_type' => $eventType, 'phone' => $phone]);
    }

    send_json(200, ['ok' => true, 'ignored' => 'unknown_event']);
} catch (Exception $e) {
    send_json(500, ['ok' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
}
