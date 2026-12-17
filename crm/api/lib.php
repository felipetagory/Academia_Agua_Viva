<?php
/**
 * Biblioteca compartilhada do CRM Água Viva (PHP 7.4+ / 8.x).
 * Comunicação com Firestore REST API v1, Firebase Auth e Tintim REST API v2.
 */

date_default_timezone_set('America/Sao_Paulo');

function send_json($code, $payload) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function load_config() {
    $path = __DIR__ . '/config.php';
    if (!file_exists($path)) {
        send_json(500, [
            'ok' => false,
            'error' => 'config_missing',
            'message' => 'Arquivo config.php não encontrado em crm/api/config.php.'
        ]);
    }
    $cfg = require $path;
    if (!is_array($cfg)) {
        send_json(500, ['ok' => false, 'error' => 'config_invalid']);
    }
    return $cfg;
}

function normalize_phone($raw) {
    return preg_replace('/\D+/', '', (string)$raw);
}

function base64url_encode($data) {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function http_request($method, $url, $headers = [], $body = null, $timeout = 20) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

    $hdrs = $headers;
    if ($body !== null) {
        $payload = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $hasCt = false;
        foreach ($hdrs as $h) {
            if (stripos($h, 'content-type:') === 0) {
                $hasCt = true;
                break;
            }
        }
        if (!$hasCt) {
            $hdrs[] = 'Content-Type: application/json';
        }
    }
    if (!empty($hdrs)) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $hdrs);
    }

    $resp = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false) {
        return ['status' => 0, 'error' => $err, 'body' => null, 'raw' => ''];
    }
    $decoded = json_decode($resp, true);
    return ['status' => $status, 'error' => null, 'body' => $decoded, 'raw' => $resp];
}

function firebase_get_access_token($sa) {
    $cacheFile = sys_get_temp_dir() . '/av_crm_fs_token.json';
    if (file_exists($cacheFile)) {
        $cached = json_decode(@file_get_contents($cacheFile), true);
        if (is_array($cached) && !empty($cached['access_token']) && !empty($cached['expires_at']) && $cached['expires_at'] > time() + 60) {
            return $cached['access_token'];
        }
    }

    $now = time();
    $header = base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $claims = base64url_encode(json_encode([
        'iss' => $sa['client_email'],
        'scope' => 'https://www.googleapis.com/auth/datastore',
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
    ]));

    $signingInput = $header . '.' . $claims;
    $signature = '';
    $ok = openssl_sign($signingInput, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256);
    if (!$ok) {
        throw new Exception('Falha ao assinar JWT da Service Account Firebase.');
    }
    $jwt = $signingInput . '.' . base64url_encode($signature);

    $postFields = http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt,
    ]);

    $res = http_request(
        'POST',
        'https://oauth2.googleapis.com/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        $postFields
    );

    if ($res['status'] < 200 || $res['status'] >= 300 || empty($res['body']['access_token'])) {
        throw new Exception('Erro ao obter access_token do Google OAuth: HTTP ' . $res['status'] . ' ' . $res['raw']);
    }

    $token = $res['body']['access_token'];
    $expiresIn = isset($res['body']['expires_in']) ? (int)$res['body']['expires_in'] : 3600;
    @file_put_contents($cacheFile, json_encode([
        'access_token' => $token,
        'expires_at' => $now + min($expiresIn, 3000),
    ]));

    return $token;
}

function fs_encode_value($v) {
    if ($v === null) {
        return ['nullValue' => null];
    }
    if (is_bool($v)) {
        return ['booleanValue' => $v];
    }
    if (is_int($v)) {
        return ['integerValue' => (string)$v];
    }
    if (is_float($v)) {
        return ['doubleValue' => $v];
    }
    if (is_string($v)) {
        return ['stringValue' => $v];
    }
    if (is_array($v)) {
        $isAssoc = array_keys($v) !== range(0, count($v) - 1);
        if (empty($v)) {
            return ['arrayValue' => ['values' => []]];
        }
        if ($isAssoc) {
            $fields = [];
            foreach ($v as $k => $val) {
                $fields[(string)$k] = fs_encode_value($val);
            }
            return ['mapValue' => ['fields' => $fields]];
        }
        $vals = [];
        foreach ($v as $val) {
            $vals[] = fs_encode_value($val);
        }
        return ['arrayValue' => ['values' => $vals]];
    }
    return ['stringValue' => (string)$v];
}

function fs_decode_value($v) {
    if (!is_array($v)) return null;
    if (array_key_exists('nullValue', $v)) return null;
    if (array_key_exists('booleanValue', $v)) return (bool)$v['booleanValue'];
    if (array_key_exists('integerValue', $v)) return (int)$v['integerValue'];
    if (array_key_exists('doubleValue', $v)) return (float)$v['doubleValue'];
    if (array_key_exists('stringValue', $v)) return (string)$v['stringValue'];
    if (array_key_exists('timestampValue', $v)) return (string)$v['timestampValue'];
    if (array_key_exists('mapValue', $v)) {
        $out = [];
        $fields = isset($v['mapValue']['fields']) ? $v['mapValue']['fields'] : [];
        foreach ($fields as $k => $val) {
            $out[$k] = fs_decode_value($val);
        }
        return $out;
    }
    if (array_key_exists('arrayValue', $v)) {
        $out = [];
        $vals = isset($v['arrayValue']['values']) ? $v['arrayValue']['values'] : [];
        foreach ($vals as $val) {
            $out[] = fs_decode_value($val);
        }
        return $out;
    }
    return null;
}

function fs_decode_doc($doc) {
    if (!is_array($doc) || empty($doc['fields'])) {
        return [];
    }
    $out = [];
    foreach ($doc['fields'] as $k => $v) {
        $out[$k] = fs_decode_value($v);
    }
    return $out;
}

function fs_get_lead($projectId, $accessToken, $phone) {
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
         . '/databases/(default)/documents/leads/' . rawurlencode($phone);
    $res = http_request('GET', $url, ['Authorization: Bearer ' . $accessToken]);
    if ($res['status'] === 404) {
        return null;
    }
    if ($res['status'] < 200 || $res['status'] >= 300) {
        throw new Exception('Erro ao ler lead no Firestore: HTTP ' . $res['status'] . ' ' . $res['raw']);
    }
    return fs_decode_doc($res['body']);
}

function fs_upsert_lead($projectId, $accessToken, $phone, $fields) {
    $encodedFields = [];
    $maskParams = [];
    foreach ($fields as $k => $v) {
        $encodedFields[$k] = fs_encode_value($v);
        $maskParams[] = 'updateMask.fieldPaths=' . rawurlencode($k);
    }
    $query = implode('&', $maskParams);
    $url = 'https://firestore.googleapis.com/v1/projects/' . rawurlencode($projectId)
         . '/databases/(default)/documents/leads/' . rawurlencode($phone) . '?' . $query;

    $res = http_request(
        'PATCH',
        $url,
        ['Authorization: Bearer ' . $accessToken],
        ['fields' => $encodedFields]
    );
    if ($res['status'] < 200 || $res['status'] >= 300) {
        throw new Exception('Erro ao gravar lead no Firestore: HTTP ' . $res['status'] . ' ' . $res['raw']);
    }
    return fs_decode_doc($res['body']);
}

function get_bearer_token() {
    $auth = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $auth = $v;
                break;
            }
        }
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
        return trim($m[1]);
    }
    return null;
}

function verify_firebase_id_token($apiKey, $idToken) {
    if (!$idToken) return null;
    $url = 'https://identitytoolkit.googleapis.com/v1/accounts:lookup?key=' . rawurlencode($apiKey);
    $res = http_request('POST', $url, [], ['idToken' => $idToken]);
    if ($res['status'] !== 200 || empty($res['body']['users'][0])) {
        return null;
    }
    $u = $res['body']['users'][0];
    return !empty($u['email']) ? $u['email'] : (!empty($u['localId']) ? $u['localId'] : 'authenticated');
}

function tintim_api($method, $path, $token, $body = null) {
    $url = 'https://s.tintim.app/api/v2' . $path;
    return http_request($method, $url, ['Authorization: Bearer ' . $token], $body);
}

function map_tintim_source_label($sourceRaw) {
    $s = strtolower(trim((string)$sourceRaw));
    if ($s === 'google' || $s === 'google ads') return 'Google Ads';
    if ($s === 'meta' || $s === 'meta ads' || $s === 'facebook') return 'Meta Ads';
    if ($s === 'unknown' || $s === 'outras' || $s === 'tracked_link') return 'Outras';
    if ($s === 'untracked' || $s === 'não rastreada' || $s === 'nao rastreada') return 'Não rastreada';
    return $sourceRaw ? (string)$sourceRaw : 'Não rastreada';
}

function parse_modal_message($text) {
    $clean = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}]/u', '', (string)$text);
    $out = [];
    if (preg_match('/interesse em\s+(.+?)\s+no turno da\s+([A-Za-zÀ-ÿ]+)/iu', $clean, $m)) {
        $modFull = trim($m[1]);
        $turno = trim($m[2]);
        if (preg_match('/^(.+?)\s*\(([^)]+)\)$/', $modFull, $im)) {
            $out['modalidade'] = trim($im[1]);
            $out['idade'] = trim($im[2]);
        } else {
            $out['modalidade'] = $modFull;
        }
        $out['turno'] = $turno;
    }
    return $out;
}

function detect_price_message($text) {
    $t = (string)$text;
    if ($t === '') return false;
    return (bool)preg_match('/(matr[ií]cula|mensalidade|pacote\s+de\s+6|190,00|180,00|160,00|210,00|45,00)/iu', $t);
}

function calc_response_seconds($firstIso, $respIso) {
    if (!$firstIso || !$respIso) return null;
    $t1 = strtotime((string)$firstIso);
    $t2 = strtotime((string)$respIso);
    if ($t1 === false || $t2 === false) return null;
    $diff = $t2 - $t1;
    return $diff >= 0 ? (int)$diff : 0;
}
