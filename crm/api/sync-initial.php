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

try {
    $fsToken = firebase_get_access_token($cfg['firebase_service_account']);
    $projectId = $cfg['firebase_project_id'];

    $res = tintim_api(
        'GET',
        '/accounts/' . rawurlencode($cfg['tintim_account_code']) . '/leads?page_size=30&ordering=-last_message_datetime',
        $cfg['tintim_token']
    );

    if ($res['status'] < 200 || $res['status'] >= 300 || !isset($res['body']['results'])) {
        send_json(502, ['ok' => false, 'error' => 'tintim_api_error', 'detail' => $res['raw']]);
    }

    $synced = 0;
    $enriched = 0;
    $maxEnrich = 15;

    foreach ($res['body']['results'] as $l) {
        $phone = normalize_phone(isset($l['phone']) ? $l['phone'] : '');
        if (!$phone) continue;

        $existing = fs_get_lead($projectId, $fsToken, $phone);
        $statusId = isset($l['status_id']) ? (int)$l['status_id'] : null;
        $statusName = isset($l['status_name']) ? (string)$l['status_name'] : '';
        $firstRespStatus = isset($l['first_response_status']) ? (string)$l['first_response_status'] : '';

        if ($statusId === 168819) {
            $crmCol = 'matriculado';
        } elseif ($statusId === 169211) {
            $crmCol = 'agendado';
        } elseif ($existing && !empty($existing['crm_column'])) {
            $crmCol = $existing['crm_column'];
        } elseif ($firstRespStatus === 'responded') {
            $crmCol = 'em_atendimento';
        } else {
            $crmCol = 'novo';
        }

        $origin = isset($l['origin']) && is_array($l['origin']) ? $l['origin'] : [];
        $srcRaw = isset($l['source']) ? strtolower((string)$l['source']) : '';

        $fields = [
            'tintim_lead_id' => (int)$l['id'],
            'phone' => $phone,
            'name' => !empty($l['name']) ? (string)$l['name'] : (isset($existing['name']) ? $existing['name'] : $phone),
            'source' => map_tintim_source_label($srcRaw),
            'tintim_status_id' => $statusId,
            'tintim_status_name' => $statusName,
            'first_response_status' => $firstRespStatus,
            'first_interaction_at' => isset($l['first_message_datetime']) ? $l['first_message_datetime'] : null,
            'last_interaction_at' => isset($l['last_message_datetime']) ? $l['last_message_datetime'] : null,
            'sale_amount' => isset($l['sale_amount']) ? (float)$l['sale_amount'] : (isset($existing['sale_amount']) ? $existing['sale_amount'] : 0.0),
            'utm_campaign' => isset($origin['utm_campaign']) ? (string)$origin['utm_campaign'] : (isset($existing['utm_campaign']) ? $existing['utm_campaign'] : ''),
            'utm_term' => isset($origin['utm_term']) ? (string)$origin['utm_term'] : (isset($existing['utm_term']) ? $existing['utm_term'] : ''),
            'crm_column' => $crmCol,
            'awaiting_reply' => ($existing && isset($existing['awaiting_reply'])) ? $existing['awaiting_reply'] : ($firstRespStatus === 'awaiting'),
            'updated_at' => date('c'),
        ];

        // Enriquece até 15 leads recentes (google ou unknown) com histórico de mensagens
        if ($enriched < $maxEnrich && ($srcRaw === 'google' || $srcRaw === 'unknown')) {
            $mRes = tintim_api(
                'GET',
                '/accounts/' . rawurlencode($cfg['tintim_account_code']) . '/leads/' . (int)$l['id'] . '/messages?page_size=15',
                $cfg['tintim_token']
            );
            if ($mRes['status'] >= 200 && $mRes['status'] < 300 && !empty($mRes['body']['results'])) {
                $msgs = $mRes['body']['results'];
                $newest = $msgs[0];
                $newestText = isset($newest['message']) ? (string)$newest['message'] : '';
                $newestFromMe = array_key_exists('from_me', $newest) ? $newest['from_me'] : null;

                $preview = '[Mídia/Áudio]';
                if ($newestText !== '') {
                    $preview = function_exists('mb_substr') ? mb_substr($newestText, 0, 280, 'UTF-8') : substr($newestText, 0, 280);
                }

                $fields['last_message_text'] = $preview;
                $fields['last_message_from_me'] = $newestFromMe;
                $fields['last_message_at'] = isset($newest['message_datetime']) ? $newest['message_datetime'] : null;
                $fields['awaiting_reply'] = ($newestFromMe === false);

                $firstInAt = null;
                $firstOutAt = null;
                foreach (array_reverse($msgs) as $m) {
                    $fm = array_key_exists('from_me', $m) ? $m['from_me'] : null;
                    $txt = isset($m['message']) ? (string)$m['message'] : '';
                    $dt = isset($m['message_datetime']) ? $m['message_datetime'] : null;
                    if ($fm === false) {
                        if ($firstInAt === null) $firstInAt = $dt;
                        $parsed = parse_modal_message($txt);
                        if (!empty($parsed['modalidade'])) $fields['modalidade'] = $parsed['modalidade'];
                        if (!empty($parsed['turno'])) $fields['turno'] = $parsed['turno'];
                        if (!empty($parsed['idade'])) $fields['idade'] = $parsed['idade'];
                    } elseif ($fm === true) {
                        if ($firstOutAt === null) $firstOutAt = $dt;
                        if (detect_price_message($txt)) {
                            $fields['price_sent'] = true;
                            $fields['price_sent_at'] = $dt;
                        }
                    }
                }
                if ($firstOutAt !== null) {
                    $fields['first_response_at'] = $firstOutAt;
                    $sec = calc_response_seconds($firstInAt ? $firstInAt : $fields['first_interaction_at'], $firstOutAt);
                    if ($sec !== null) {
                        $fields['first_response_seconds'] = $sec;
                    }
                }
                $enriched++;
            }
        }

        fs_upsert_lead($projectId, $fsToken, $phone, $fields);
        $synced++;
    }

    send_json(200, ['ok' => true, 'synced' => $synced, 'enriched' => $enriched]);
} catch (Exception $e) {
    send_json(500, ['ok' => false, 'error' => 'server_error', 'message' => $e->getMessage()]);
}
