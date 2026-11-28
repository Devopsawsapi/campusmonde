<?php
/* =========================================================
   CAMPUS MONDE — passerelles de paiement réelles
   - MaishaPay  : collecte Mobile Money (REST serveur à serveur) et carte bancaire (page Checkout hébergée)
   - Digitwace  : collecte Mobile Money (WacePay PayIn) et décaissement vers un portefeuille (WacePay Business)

   Toutes les clés se lisent dans les variables d'environnement (Railway → Variables, ou .env en local).
   Aucune clé n'est jamais envoyée au navigateur, ni enregistrée en base.

   Règle de sécurité : un paiement n'est jamais validé sur la seule foi d'une notification reçue.
   À chaque notification, le serveur interroge lui-même le prestataire avant de passer le paiement à « payé ».
   ========================================================= */
declare(strict_types=1);

const GW_NAMES = ['maishapay' => 'MaishaPay', 'digitwace' => 'Digitwace', 'manual' => 'Manuel', 'simulation' => 'Simulation'];

/* ---------- Configuration ---------- */
function gw_cfg(): array {
    static $c = null;
    if ($c !== null) return $c;
    $c = [
        'maishapay' => [
            'public'   => env('MAISHAPAY_PUBLIC_KEY', ''),
            'secret'   => env('MAISHAPAY_SECRET_KEY', ''),
            'mode'     => (int)env('MAISHAPAY_MODE', '0'), // 0 = sandbox, 1 = live
            'currency' => env('MAISHAPAY_CURRENCY', 'FCFA'), // MaishaPay attend USD, CDF, FCFA ou EURO
            'collect'  => env('MAISHAPAY_COLLECT_URL', 'https://marchand.maishapay.online/api/payment/rest/vers1.0/merchant'),
            'check'    => env('MAISHAPAY_CHECK_URL', 'https://marchand.maishapay.online/api/transaction/rest/v2/check'),
            'checkout' => env('MAISHAPAY_CHECKOUT_URL', 'https://marchand.maishapay.online/payment/vers1.0/merchant/checkout'),
            'op_mtn'   => env('MAISHAPAY_PROVIDER_MTN', 'MTN'),
            'op_airtel'=> env('MAISHAPAY_PROVIDER_AIRTEL', 'AIRTEL'),
        ],
        'digitwace' => [
            // Collecte (WacePay PayIn)
            'payin'    => rtrim(env('DIGITWACE_PAYIN_URL', 'https://payinws.wacepay.com/api/v1'), '/'),
            'public'   => env('DIGITWACE_PUBLIC_KEY', ''),
            'private'  => env('DIGITWACE_PRIVATE_KEY', ''),
            'sub'      => env('DIGITWACE_SUBSCRIPTION_KEY', ''),
            'country'  => env('DIGITWACE_COUNTRY', 'CG'),
            'currency' => env('DIGITWACE_CURRENCY', 'XAF'),
            'op_mtn'   => env('DIGITWACE_OPERATOR_MTN', 'MTN'),
            'op_airtel'=> env('DIGITWACE_OPERATOR_AIRTEL', 'AIRTEL'),
            // Décaissement (WacePay Business)
            'biz'      => rtrim(env('DIGITWACE_BUSINESS_URL', ''), '/'),
            'email'    => env('DIGITWACE_BUSINESS_EMAIL', ''),
            'password' => env('DIGITWACE_BUSINESS_PASSWORD', ''),
            'sender'   => env('DIGITWACE_SENDER_CODE', ''),
            'payer'    => env('DIGITWACE_PAYER_CODE', ''),
            'svc_mtn'  => env('DIGITWACE_SERVICE_MTN', ''),
            'svc_airtel'=> env('DIGITWACE_SERVICE_AIRTEL', ''),
            'city'     => env('DIGITWACE_PAYOUT_CITY', 'Brazzaville'),
            'reason'   => env('DIGITWACE_REASON', ''),
            'relation' => env('DIGITWACE_RELATION', ''),
            'origin'   => env('DIGITWACE_ORIGIN_FUND', ''),
        ],
    ];
    return $c;
}
// Quelles fonctions sont utilisables avec les clés présentes ?
function gw_ready(): array {
    $c = gw_cfg(); $m = $c['maishapay']; $d = $c['digitwace'];
    $mp = $m['public'] !== '' && $m['secret'] !== '';
    $dwIn = $d['public'] !== '' && $d['private'] !== '' && $d['sub'] !== '';
    $dwOut = $d['biz'] !== '' && $d['email'] !== '' && $d['password'] !== '' && $d['sender'] !== '' && $d['reason'] !== '' && $d['relation'] !== '' && $d['origin'] !== '' && ($d['svc_mtn'] !== '' || $d['svc_airtel'] !== '');
    return [
        'maishapay' => ['momo' => $mp, 'card' => $mp, 'payout' => false, 'sandbox' => $m['mode'] === 0],
        'digitwace' => ['momo' => $dwIn, 'card' => false, 'payout' => $dwOut],
    ];
}
// Prestataires choisis par l'administrateur (réglages en base)
function gw_choice(): array {
    return [
        'momo'   => setting('gw_momo', 'maishapay'),
        'card'   => setting('gw_card', 'maishapay'),
        'payout' => setting('gw_payout', 'manual'),
    ];
}
function app_base(): string {
    $u = env('APP_URL');
    if ($u) return rtrim($u, '/');
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost'));
}

/* ---------- Client HTTP ---------- */
// Retourne ['code' => statut HTTP, 'body' => texte, 'json' => tableau|null, 'headers' => [nom => valeur]]
function gw_http(string $method, string $url, array $headers = [], $body = null, bool $follow = true, int $timeout = 30): array {
    $ch = curl_init($url);
    $h = [];
    if (is_array($body) && !in_array('Content-Type: application/x-www-form-urlencoded', $headers, true)) { $body = json_encode($body, JSON_UNESCAPED_UNICODE); $headers[] = 'Content-Type: application/json'; }
    elseif (is_array($body)) $body = http_build_query($body);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$h) { $p = explode(':', $line, 2); if (count($p) === 2) $h[strtolower(trim($p[0]))] = trim($p[1]); return strlen($line); },
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false) { logline("[paiement] échec réseau vers " . parse_url($url, PHP_URL_HOST) . " : $err"); throw new RuntimeException('GATEWAY_UNREACHABLE'); }
    $j = json_decode((string)$res, true);
    return ['code' => $code, 'body' => (string)$res, 'json' => is_array($j) ? $j : null, 'headers' => $h];
}
// Cherche la première valeur non vide parmi plusieurs clés possibles (les réponses varient selon les versions d'API)
function gw_pick(?array $a, array $keys) {
    if (!$a) return null;
    foreach ($keys as $k) {
        $v = $a;
        foreach (explode('.', $k) as $part) { if (!is_array($v) || !array_key_exists($part, $v)) { $v = null; break; } $v = $v[$part]; }
        if ($v !== null && $v !== '' && !is_array($v)) return $v;
    }
    return null;
}
// Traduit le statut d'un prestataire en 'paid' | 'failed' | 'pending'
function gw_norm_status($s): string {
    $s = strtoupper(trim((string)$s));
    if (in_array($s, ['PAID', 'SUCCESS', 'SUCCESSFUL', 'SUCCEEDED', 'COMPLETED', 'COMPLETE', 'APPROVED', 'CONFIRMED', 'VALIDATED', 'DONE', 'OK'], true)) return 'paid';
    if (in_array($s, ['FAILED', 'FAILURE', 'FAIL', 'REJECTED', 'DECLINED', 'CANCEL', 'CANCELED', 'CANCELLED', 'EXPIRED', 'ERROR', 'REFUSED', 'TIMEOUT'], true)) return 'failed';
    return 'pending';
}
function gw_log(string $who, string $what, array $r): void {
    logline("[paiement] $who $what → HTTP {$r['code']} " . mb_substr(preg_replace('/\s+/', ' ', $r['body']), 0, 300));
}
// Numéro au format international sans « + » (ex. 242061234567)
function gw_msisdn(string $phone): string { return preg_replace('/\D+/', '', $phone); }

/* =========================================================
   MaishaPay
   ========================================================= */
function mp_keys(): array {
    $m = gw_cfg()['maishapay'];
    return ['gatewayMode' => $m['mode'], 'publicApiKey' => $m['public'], 'secretApiKey' => $m['secret']];
}
// Collecte Mobile Money : envoie la demande de paiement (push USSD) sur le téléphone du candidat.
function mp_collect(array $p, array $cust): array {
    $m = gw_cfg()['maishapay'];
    $body = mp_keys() + [
        'transactionReference' => $p['ref'],
        'amount'               => (float)$p['amount'],
        'currency'             => $m['currency'],
        'customerFullName'     => $cust['name'],
        'customerPhoneNumber'  => '+' . gw_msisdn($p['phone']),
        'customerEmailAddress' => $cust['email'],
        'chanel'               => 'MOBILEMONEY',
        'provider'             => $p['method'] === 'mtn' ? $m['op_mtn'] : $m['op_airtel'],
        'walletID'             => '+' . gw_msisdn($p['phone']),
        'callbackUrl'          => app_base() . '/api/pay/notify/maishapay?ref=' . rawurlencode($p['ref']),
    ];
    $r = gw_http('POST', $m['collect'], [], $body);
    gw_log('MaishaPay', "collecte {$p['ref']}", $r);
    $d = $r['json']['original']['data'] ?? ($r['json']['data'] ?? ($r['json'] ?? []));
    $code = (int)gw_pick($d, ['statusCode', 'status']);
    $desc = strtoupper((string)gw_pick($d, ['statusDescription', 'message']));
    $okHttp = $r['code'] >= 200 && $r['code'] < 300;
    if ($okHttp && (in_array($code, [200, 201, 202], true) || in_array($desc, ['ACCEPTED', 'PENDING', 'SUCCESS', 'OK'], true))) {
        return ['provider' => 'maishapay', 'provider_ref' => (string)(gw_pick($d, ['transactionId', 'transaction_id', 'id']) ?? ''), 'redirect' => null];
    }
    throw new RuntimeException('GATEWAY_REFUSED:' . ($desc ?: ('HTTP ' . $r['code'])));
}
// Carte bancaire : le serveur crée la session de paiement, puis le candidat est redirigé vers la page sécurisée de MaishaPay.
// Les clés ne passent jamais par le navigateur.
function mp_checkout(array $p): array {
    $m = gw_cfg()['maishapay'];
    $form = mp_keys() + [
        'montant'     => (string)$p['amount'],
        'devise'      => $m['currency'],
        'callbackUrl' => app_base() . '/api/pay/return/maishapay?ref=' . rawurlencode($p['ref']),
    ];
    $r = gw_http('POST', $m['checkout'], ['Content-Type: application/x-www-form-urlencoded'], $form, false);
    gw_log('MaishaPay', "checkout {$p['ref']}", $r);
    $loc = $r['headers']['location'] ?? (string)gw_pick($r['json'], ['url', 'redirect', 'redirectUrl', 'checkoutUrl', 'data.url', 'data.redirectUrl', 'data.checkoutUrl']);
    if ($loc !== '' && preg_match('#^https://#i', $loc)) return ['provider' => 'maishapay', 'provider_ref' => '', 'redirect' => $loc];
    if ($loc !== '' && str_starts_with($loc, '/')) return ['provider' => 'maishapay', 'provider_ref' => '', 'redirect' => 'https://' . parse_url($m['checkout'], PHP_URL_HOST) . $loc];
    throw new RuntimeException('GATEWAY_REFUSED:checkout');
}
// Vérification de l'état d'une transaction auprès de MaishaPay.
function mp_check(array $p): string {
    $m = gw_cfg()['maishapay'];
    // Mobile Money : recherche par notre référence (useRef=1). Carte : par la référence MaishaPay reçue au retour du candidat.
    $byRef = $p['method'] !== 'card' || $p['provider_ref'] === '';
    $url = $m['check'] . ($byRef ? '?useRef=1' : '');
    $r = gw_http('POST', $url, [], mp_keys() + ['transactionId' => $byRef ? $p['ref'] : $p['provider_ref']], true, 20);
    if ($r['code'] < 200 || $r['code'] >= 300) { gw_log('MaishaPay', "vérification {$p['ref']}", $r); return 'pending'; }
    $j = $r['json'];
    $st = gw_pick($j, ['status', 'data.status', 'original.data.status', 'data.transactionStatus', 'transactionStatus']);
    $desc = gw_pick($j, ['statusDescription', 'data.statusDescription', 'original.data.statusDescription']);
    $out = gw_norm_status((string)$st);
    if ($out === 'pending' && $desc !== null) $out = gw_norm_status((string)$desc);
    // Le code « 202 Accepted » signifie seulement que la demande est partie : on reste en attente.
    return $out;
}

/* =========================================================
   Digitwace — collecte (WacePay PayIn)
   ========================================================= */
function dw_payin_token(bool $fresh = false): string {
    $d = gw_cfg()['digitwace'];
    $tok = setting('dw_payin_tok'); $exp = (int)setting('dw_payin_exp', '0');
    if (!$fresh && $tok !== '' && $exp > time() + 60) return $tok;
    $r = gw_http('GET', $d['payin'] . '/payments/get-token', ['Authorization: Basic ' . base64_encode($d['public'] . ':' . $d['private'])], null, true, 20);
    $tok = (string)(gw_pick($r['json'], ['token', 'data.token', 'access_token']) ?? '');
    if ($tok === '') { gw_log('Digitwace', 'jeton PayIn', $r); throw new RuntimeException('GATEWAY_AUTH'); }
    $expAt = gw_pick($r['json'], ['expiresAt', 'data.expiresAt']);
    $ts = $expAt ? (is_numeric($expAt) ? (int)$expAt : (int)strtotime((string)$expAt)) : 0;
    set_setting('dw_payin_tok', $tok); set_setting('dw_payin_exp', (string)($ts > time() ? $ts : time() + 1800));
    return $tok;
}
function dw_payin_headers(): array {
    $d = gw_cfg()['digitwace'];
    return ['Authorization: Bearer ' . dw_payin_token(), 'wp-subscription-key: ' . $d['sub']];
}
function dw_collect(array $p, array $cust): array {
    $d = gw_cfg()['digitwace'];
    $body = [
        'currency'        => $d['currency'],
        'amount'          => (int)$p['amount'],
        'referenceId'     => $p['ref'],
        'customer_msisdn' => (int)gw_msisdn($p['phone']),
        'customer_name'   => $cust['name'],
        'customer_email'  => $cust['email'],
        'countryCode'     => $d['country'],
        'callback_url'    => app_base() . '/api/pay/notify/digitwace?ref=' . rawurlencode($p['ref']),
        'operator'        => $p['method'] === 'mtn' ? $d['op_mtn'] : $d['op_airtel'],
    ];
    $r = gw_http('POST', $d['payin'] . '/payments/create', dw_payin_headers(), $body);
    if ($r['code'] === 401) { dw_payin_token(true); $r = gw_http('POST', $d['payin'] . '/payments/create', dw_payin_headers(), $body); }
    gw_log('Digitwace', "collecte {$p['ref']}", $r);
    $j = $r['json'];
    $st = gw_pick($j, ['data.status', 'status']);
    if ($r['code'] >= 200 && $r['code'] < 300 && gw_norm_status((string)$st) !== 'failed') {
        return ['provider' => 'digitwace', 'provider_ref' => (string)(gw_pick($j, ['data.transaction_id', 'data.transactionId', 'data.reference', 'data.id', 'transaction_id']) ?? ''), 'redirect' => null];
    }
    throw new RuntimeException('GATEWAY_REFUSED:' . (gw_pick($j, ['message', 'data.message']) ?? ('HTTP ' . $r['code'])));
}
function dw_check(array $p): string {
    $d = gw_cfg()['digitwace'];
    $r = gw_http('GET', $d['payin'] . '/payments/check-status', array_merge(dw_payin_headers(), ['referenceId: ' . $p['ref']]), null, true, 20);
    if ($r['code'] === 401) { dw_payin_token(true); $r = gw_http('GET', $d['payin'] . '/payments/check-status', array_merge(dw_payin_headers(), ['referenceId: ' . $p['ref']]), null, true, 20); }
    if ($r['code'] < 200 || $r['code'] >= 300) { gw_log('Digitwace', "vérification {$p['ref']}", $r); return 'pending'; }
    return gw_norm_status((string)gw_pick($r['json'], ['data.status', 'data.transaction.status', 'data.payment_status', 'status_text']));
}

/* =========================================================
   Digitwace — décaissement (WacePay Business)
   Étapes : connexion → bénéficiaire → transaction vers le portefeuille → confirmation → suivi du statut
   ========================================================= */
function dw_biz_token(bool $fresh = false): string {
    $d = gw_cfg()['digitwace'];
    $tok = setting('dw_biz_tok'); $exp = (int)setting('dw_biz_exp', '0');
    if (!$fresh && $tok !== '' && $exp > time() + 60) return $tok;
    $r = gw_http('POST', $d['biz'] . '/login', [], ['email' => $d['email'], 'password' => $d['password']], true, 20);
    $tok = (string)(gw_pick($r['json'], ['access_token', 'data.access_token', 'token']) ?? '');
    if ($tok === '') { gw_log('Digitwace', 'connexion Business', $r); throw new RuntimeException('GATEWAY_AUTH'); }
    $ttl = (int)(gw_pick($r['json'], ['expires_in', 'data.expires_in']) ?? 3600);
    set_setting('dw_biz_tok', $tok); set_setting('dw_biz_exp', (string)(time() + max(300, $ttl)));
    return $tok;
}
function dw_biz(string $method, string $path, ?array $body = null): array {
    $d = gw_cfg()['digitwace'];
    $r = gw_http($method, $d['biz'] . $path, ['Authorization: Bearer ' . dw_biz_token()], $body);
    if ($r['code'] === 401) $r = gw_http($method, $d['biz'] . $path, ['Authorization: Bearer ' . dw_biz_token(true)], $body);
    gw_log('Digitwace', "Business $method $path", $r);
    return $r;
}
function dw_biz_ok(array $r): bool {
    $s = gw_pick($r['json'], ['status', 'stauts', 'code']);
    return $r['code'] >= 200 && $r['code'] < 300 && ($s === null || in_array((int)$s, [200, 201, 2000], true) || $s === true);
}
// $o = payout (ligne de la table payouts) ; $b = bénéficiaire (prénom, nom, téléphone, pièce d'identité…)
function dw_payout(array $o, array $b): array {
    $d = gw_cfg()['digitwace'];
    $svc = $o['method'] === 'mtn' ? $d['svc_mtn'] : $d['svc_airtel'];
    if ($svc === '') throw new RuntimeException('GATEWAY_REFUSED:service ' . strtoupper($o['method']) . ' non configuré');
    $msisdn = gw_msisdn($o['phone']);
    $ben = dw_biz('POST', '/beneficiary/create', [
        'firstName' => $b['first'], 'lastName' => $b['last'], 'address' => $b['address'] ?: $d['city'], 'phone' => $msisdn, 'mobile' => $msisdn,
        'country' => $d['country'], 'city' => $b['city'] ?: $d['city'], 'email' => $b['email'], 'idNumber' => $b['idNumber'], 'idType' => $b['idType'],
        'sender_code' => $d['sender'], 'occupation' => 'Etudiant', 'nationality' => $b['nationality'] ?: 'CG', 'comment' => 'Remboursement ' . $o['ref'],
        'zipcode' => '', 'dateOfBirth' => $b['dob'], 'dateExpireId' => $b['idExpire'], 'dob' => $b['dob'], 'expire_date' => $b['idExpire'], 'pep' => 0, 'updateIfExist' => true,
    ]);
    $benCode = (string)(gw_pick($ben['json'], ['beneficiary.code', 'beneficiary.beneficiaryCode', 'beneficiary.reference', 'beneficiary.code_beneficiary', 'beneficiary.id', 'code', 'reference']) ?? '');
    if (!dw_biz_ok($ben) || $benCode === '') throw new RuntimeException('GATEWAY_REFUSED:' . (gw_pick($ben['json'], ['messages', 'message']) ?? 'bénéficiaire refusé'));
    $tx = [
        'payoutCountry' => $d['country'], 'payoutCity' => $b['city'] ?: $d['city'], 'receiveCurrency' => $o['currency'], 'amountToPaid' => (string)$o['amount'],
        'service' => $svc, 'senderCode' => $d['sender'], 'beneficiaryCode' => $benCode, 'sendingCurrency' => $o['currency'],
        'mobileReceiveNumber' => $msisdn, 'fromCountry' => $d['country'], 'originFund' => $d['origin'], 'reason' => $d['reason'], 'relation' => $d['relation'],
    ];
    if ($d['payer'] !== '') $tx['payerCode'] = $d['payer'];
    $t = dw_biz('POST', '/transaction/wallet/create', $tx);
    $ref = (string)(gw_pick($t['json'], ['transaction.reference', 'transaction.ref', 'transaction.code', 'transaction.id', 'reference']) ?? '');
    if (!dw_biz_ok($t) || $ref === '') throw new RuntimeException('GATEWAY_REFUSED:' . (gw_pick($t['json'], ['messages', 'message']) ?? 'transaction refusée'));
    $c = dw_biz('POST', '/transaction/confirm', ['reference' => $ref]);
    if (!dw_biz_ok($c)) throw new RuntimeException('GATEWAY_REFUSED:confirmation ' . (gw_pick($c['json'], ['messages', 'message']) ?? ''));
    return ['provider_ref' => $ref, 'beneficiary' => $benCode];
}
// Statuts Digitwace : PAID → payé ; CANCEL → échoué ; PENDING / WAITING CONFIRMATION / PROCESSING / LOCKED → en cours
function dw_payout_check(array $o): string {
    $r = dw_biz('GET', '/transaction/status/' . rawurlencode($o['provider_ref']));
    if ($r['code'] < 200 || $r['code'] >= 300) return 'pending';
    $s = strtoupper((string)gw_pick($r['json'], ['transaction.status', 'transaction.state', 'status_text', 'data.status']));
    if ($s === 'PAID') return 'paid';
    if (in_array($s, ['CANCEL', 'CANCELED', 'CANCELLED', 'FAILED', 'REJECTED'], true)) return 'failed';
    return 'pending';
}
