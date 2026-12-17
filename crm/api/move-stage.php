<?php
require_once __DIR__ . '/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    send_json(405, ['ok' => false, 'error' => 'method_not_allowed']);
}

$cfg = load_config();
$idToken = get_bearer_token();
$userEmail = verify_firebase_id_token($cfg['firebase_api_key'], $idToken);
if (!$userEmail) {
    send_json(401, ['ok' => false, 'error' => 'unauthorized']);
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    send_json(400, ['ok' => false, 'error' => 'invalid_json']);
}

$phone = normalize_phone(isset($input['phone']) ? $input['phone'] : '');
$crmColumn = isset($input['crm_column']) ? (string)$input['crm_column'] : '';
$allowedCols = ['novo', 'em_atendimento', 'followup', 'agendado', 'matriculado', 'perdido'];
if (!$phone || !in_array($crmColumn, $allowedCols, true)) {
    send_json(422, ['ok' => false, 'error' => 'invalid_params']);
}

$colLabels = [
    'novo' => 'Novo Lead',
    'em_atendimento' => 'Em Atendimento',
    'followup' => 'Follow-up / Preço',
    'agendado' => 'Experimental Agendada',
    'matriculado' => 'Matriculado',
    'perdido' => 'Perdido',
];

try {
    $fsToken = firebase_get_access_token($cfg['firebase_service_account']);
    $projectId = $cfg['firebase_project_id'];
    $existing = fs_get_lead($projectId, $fsToken, $phone);

    $nowIso = date('c');
    $prevCol = ($existing && isset($existing['crm_column'])) ? (string)$existing['crm_column'] : 'novo';
    $fields = [
        'crm_column' => $crmColumn,
        'updated_at' => $nowIso,
        'updated_by' => $userEmail,
    ];

    $changes = [];
    if ($prevCol !== $crmColumn) {
        $fields['stage_changed_at'] = $nowIso;
        $fromLabel = isset($colLabels[$prevCol]) ? $colLabels[$prevCol] : $prevCol;
        $toLabel = isset($colLabels[$crmColumn]) ? $colLabels[$crmColumn] : $crmColumn;
        $changes[] = 'Etapa: ' . $fromLabel . ' -> ' . $toLabel;
    }

    if (array_key_exists('notes', $input)) {
        $fields['notes'] = (string)$input['notes'];
        if (!$existing || !isset($existing['notes']) || (string)$existing['notes'] !== (string)$input['notes']) {
            $changes[] = 'Observação atualizada';
        }
    }
    if (array_key_exists('owner', $input)) {
        $fields['owner'] = (string)$input['owner'];
        if (!$existing || !isset($existing['owner']) || (string)$existing['owner'] !== (string)$input['owner']) {
            $changes[] = 'Responsável: ' . ($input['owner'] !== '' ? (string)$input['owner'] : 'Sem responsável');
        }
    }
    if (array_key_exists('next_action_date', $input)) {
        $fields['next_action_date'] = (string)$input['next_action_date'];
    }
    if (array_key_exists('next_action_text', $input)) {
        $fields['next_action_text'] = (string)$input['next_action_text'];
    }
    if (array_key_exists('loss_reason', $input)) {
        $fields['loss_reason'] = (string)$input['loss_reason'];
        if ($crmColumn === 'perdido' && $input['loss_reason'] !== '') {
            $changes[] = 'Motivo perda: ' . (string)$input['loss_reason'];
        }
    }

    $tintimSynced = false;
    $tintimError = null;
    $statusMap = [
        'agendado' => 169211,
        'matriculado' => 168819,
    ];

    if (isset($statusMap[$crmColumn])) {
        $targetStatusId = $statusMap[$crmColumn];
        $leadId = ($existing && !empty($existing['tintim_lead_id'])) ? (int)$existing['tintim_lead_id'] : null;

        if (!$leadId) {
            $searchRes = tintim_api(
                'GET',
                '/accounts/' . rawurlencode($cfg['tintim_account_code']) . '/leads?search=' . rawurlencode($phone),
                $cfg['tintim_token']
            );
            if ($searchRes['status'] >= 200 && $searchRes['status'] < 300 && !empty($searchRes['body']['results'][0]['id'])) {
                $leadId = (int)$searchRes['body']['results'][0]['id'];
                $fields['tintim_lead_id'] = $leadId;
            }
        }

        if ($leadId) {
            $body = [
                'status' => $targetStatusId,
                'event_id' => 'crm_' . $phone . '_' . $targetStatusId . '_' . time(),
            ];
            if ($targetStatusId === 168819) {
                $rawAmount = (isset($input['sale_amount']) && $input['sale_amount'] !== '')
                    ? (float)str_replace(',', '.', (string)$input['sale_amount'])
                    : 190.00;
                if ($rawAmount < 0) $rawAmount = 0.0;
                $body['sale_amount'] = number_format($rawAmount, 2, '.', '');
                $body['sale_datetime'] = $nowIso;
                $fields['sale_amount'] = $rawAmount;
                $changes[] = 'Venda: R$ ' . number_format($rawAmount, 2, ',', '.');
            }

            $chgRes = tintim_api(
                'POST',
                '/accounts/' . rawurlencode($cfg['tintim_account_code']) . '/leads/' . $leadId . '/status-changes',
                $cfg['tintim_token'],
                $body
            );
            if ($chgRes['status'] >= 200 && $chgRes['status'] < 300) {
                $tintimSynced = true;
                $fields['tintim_status_id'] = $targetStatusId;
                $fields['tintim_status_name'] = ($targetStatusId === 169211) ? 'Agendou Experimental' : 'Matriculou';
            } else {
                $tintimError = 'HTTP ' . $chgRes['status'] . ': ' . $chgRes['raw'];
            }
        } else {
            $tintimError = 'Lead não encontrado no Tintim pelo telefone ' . $phone;
        }
    }

    if (empty($changes)) {
        $changes[] = 'Dossiê atualizado';
    }
    $timeline = ($existing && isset($existing['timeline']) && is_array($existing['timeline'])) ? $existing['timeline'] : [];
    array_unshift($timeline, [
        'at' => $nowIso,
        'by' => $userEmail,
        'text' => implode(' • ', $changes),
    ]);
    if (count($timeline) > 20) {
        $timeline = array_slice($timeline, 0, 20);
    }
    $fields['timeline'] = $timeline;

    fs_upsert_lead($projectId, $fsToken, $phone, $fields);
    send_json(200, [
        'ok' => true,
        'phone' => $phone,
        'crm_column' => $crmColumn,
        'tintim_synced' => $tintimSynced,
        'tintim_error' => $tintimError,
    ]);
} catch (Exception $e) {
    send_json(500, ['ok' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
}
