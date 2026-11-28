<?php
/* =========================================================
   CAMPUS MONDE — paiement des frais de dossier
   Moyens : MTN Mobile Money, Airtel Money, carte bancaire (Visa / Mastercard)

   PAY_MODE=simulation : aucun argent ne circule, le candidat (ou le testeur) confirme
                         ou refuse le paiement à l'écran. Activé par défaut hors production.
   PAY_MODE=live       : appel du prestataire réel, choisi par l'administrateur :
                         MaishaPay ou Digitwace pour le Mobile Money, MaishaPay pour la carte.
                         Les clés se renseignent dans les variables d'environnement (voir gateways.php).
   Décaissement        : remboursement automatique vers le portefeuille Mobile Money du candidat
                         via Digitwace (WacePay Business), ou remboursement manuel.

   Règle de sécurité : aucun numéro de carte n'est saisi ni stocké sur ce serveur.
   Le paiement par carte se fait toujours sur la page sécurisée du prestataire.
   ========================================================= */
declare(strict_types=1);
require_once __DIR__ . '/gateways.php';

const PAY_METHODS = [
    'mtn'    => ['fr' => 'MTN Mobile Money', 'en' => 'MTN Mobile Money', 'kind' => 'momo'],
    'airtel' => ['fr' => 'Airtel Money', 'en' => 'Airtel Money', 'kind' => 'momo'],
    'card'   => ['fr' => 'Carte bancaire (Visa / Mastercard)', 'en' => 'Bank card (Visa / Mastercard)', 'kind' => 'card'],
];
const PAY_STATUS_FR = ['pending' => 'En attente', 'paid' => 'Payé', 'failed' => 'Échoué', 'cancelled' => 'Annulé', 'refunded' => 'Remboursé'];

function setting(string $k, string $def = ''): string { $r = one('select v from settings where k=?', [$k]); return $r ? $r['v'] : $def; }
function set_setting(string $k, string $v): void { q('insert into settings(k,v) values(?,?) on duplicate key update v=values(v)', [$k, $v]); }
function pay_settings(): array {
    $m = array_values(array_intersect(array_keys(PAY_METHODS), array_filter(explode(',', setting('pay_methods', 'mtn,airtel,card')))));
    return ['fee' => max(0, (int)setting('fee_amount', '0')), 'currency' => setting('fee_currency', 'XAF') ?: 'XAF', 'methods' => $m, 'mode' => PAY_MODE,
        'gw' => gw_choice(), 'ready' => gw_ready()];
}
function pay_required(): bool { $s = pay_settings(); return $s['fee'] > 0 && $s['methods']; }
function app_paid(string $appId): ?array { return one("select * from payments where app=? and status='paid' order by paid_at desc limit 1", [$appId]); }
function money(int $n, string $cur): string { return number_format($n, 0, ',', ' ') . ' ' . ($cur === 'XAF' ? 'FCFA' : $cur); }

// Numéro congolais : 9 chiffres commençant par 0 (06 = MTN ; 05 / 04 = Airtel). Accepte +242 / 242 / 00242.
// Au Congo-Brazzaville, le 0 se garde après l'indicatif : +242 06 123 45 67 → 242061234567.
function normalize_phone(string $p, string $method): ?string {
    $d = preg_replace('/\D+/', '', $p);
    if (str_starts_with($d, '00242')) $d = substr($d, 2);
    if (str_starts_with($d, '242') && strlen($d) === 12) $d = substr($d, 3);
    elseif (str_starts_with($d, '242') && strlen($d) === 11) $d = '0' . substr($d, 3);
    if (strlen($d) === 8) $d = '0' . $d;
    if (!preg_match('/^0\d{8}$/', $d)) return null;
    if ($method === 'mtn' && !str_starts_with($d, '06')) return null;
    if ($method === 'airtel' && !preg_match('/^0[45]/', $d)) return null;
    return '242' . $d;
}
function pay_public(array $p): array {
    return ['id' => $p['id'], 'ref' => $p['ref'], 'app' => $p['app'], 'method' => $p['method'], 'phone' => $p['phone'] ? '+' . substr($p['phone'], 0, 5) . '•••' . substr($p['phone'], -2) : '',
        'amount' => (int)$p['amount'], 'currency' => $p['currency'], 'status' => $p['status'], 'provider' => $p['provider'], 'providerRef' => $p['provider_ref'],
        'note' => $p['note'], 'created' => iso($p['created']), 'updated' => iso($p['updated']), 'paidAt' => iso($p['paid_at'])];
}

/* ---------- Prestataire ---------- */
// Démarre le paiement chez le prestataire. Retourne ['provider' => …, 'provider_ref' => …, 'redirect' => URL de la page de paiement (carte) ou null].
function pay_provider_init(array $p): array {
    if (PAY_MODE === 'simulation') return ['provider' => 'simulation', 'provider_ref' => 'SIM-' . strtoupper(bin2hex(random_bytes(5))), 'redirect' => null];
    $kind = PAY_METHODS[$p['method']]['kind'];
    $gw = gw_choice()[$kind]; $ready = gw_ready()[$gw][$kind] ?? false;
    if (!$ready) { logline("[paiement] prestataire « $gw » non configuré pour « $kind » : renseignez ses clés."); throw new RuntimeException('PAY_PROVIDER_NOT_CONFIGURED'); }
    $u = one('select name,email from users where id=?', [$p['uid']]);
    $cust = ['name' => $u['name'] ?? 'Candidat Campus Monde', 'email' => $u['email'] ?? ''];
    if ($kind === 'card') return mp_checkout($p);
    return $gw === 'digitwace' ? dw_collect($p, $cust) : mp_collect($p, $cust);
}
// Interroge le prestataire sur l'état d'un paiement en attente. Retourne 'pending' | 'paid' | 'failed'.
function pay_provider_check(array $p): string {
    if ($p['status'] !== 'pending' || PAY_MODE === 'simulation') return $p['status'];
    try {
        return match ($p['provider']) { 'maishapay' => mp_check($p), 'digitwace' => dw_check($p), default => 'pending' };
    } catch (RuntimeException $e) { logline('[paiement] vérification impossible ' . $p['ref'] . ' : ' . $e->getMessage()); return 'pending'; }
}
// Vérifie un paiement en attente au plus une fois toutes les 5 secondes (le navigateur interroge régulièrement).
function pay_refresh(array $p): array {
    if ($p['status'] !== 'pending' || PAY_MODE === 'simulation') return $p;
    if (strtotime($p['updated'] . ' UTC') > time() - 5) return $p;
    q('update payments set updated=? where id=? and status=\'pending\'', [now_db(), $p['id']]);
    $st = pay_provider_check($p);
    if ($st !== 'pending') pay_settle($p, $st);
    return one('select * from payments where id=?', [$p['id']]);
}
// Message d'erreur lisible quand le prestataire refuse ou ne répond pas
function pay_gateway_error(RuntimeException $e): array {
    $m = $e->getMessage();
    if ($m === 'PAY_PROVIDER_NOT_CONFIGURED') return [503, "Le paiement en ligne n'est pas encore activé. Contactez Campus Monde.", 'Online payment is not yet enabled. Please contact Campus Monde.'];
    if ($m === 'GATEWAY_UNREACHABLE') return [502, 'Le service de paiement ne répond pas. Réessayez dans quelques minutes.', 'The payment service is not responding. Please try again in a few minutes.'];
    if ($m === 'GATEWAY_AUTH') return [502, "Le service de paiement a refusé la connexion. Campus Monde a été prévenu.", 'The payment service refused the connection. Campus Monde has been notified.'];
    $why = str_starts_with($m, 'GATEWAY_REFUSED:') ? trim(substr($m, 16)) : '';
    return [502, 'Le paiement a été refusé par le service de paiement' . ($why ? " ($why)" : '') . '. Vérifiez le numéro et réessayez.', 'The payment was refused by the payment service' . ($why ? " ($why)" : '') . '. Check the number and try again.'];
}

/* ---------- Décaissements (remboursements vers Mobile Money) ---------- */
const PAYOUT_ST_FR = ['processing' => 'En cours', 'paid' => 'Versé', 'failed' => 'Échoué'];
function payout_public(array $o): array {
    return ['id' => $o['id'], 'ref' => $o['ref'], 'payment' => $o['payment'], 'provider' => $o['provider'], 'providerRef' => $o['provider_ref'], 'method' => $o['method'],
        'phone' => '+' . substr($o['phone'], 0, 5) . '•••' . substr($o['phone'], -2), 'amount' => (int)$o['amount'], 'currency' => $o['currency'], 'status' => $o['status'],
        'note' => $o['note'], 'by' => $o['by_user'], 'created' => iso($o['created']), 'updated' => iso($o['updated'])];
}
// Applique le résultat final d'un décaissement (une seule fois)
function payout_settle(array $o, string $st): void {
    if ($o['status'] !== 'processing' || !in_array($st, ['paid', 'failed'], true)) return;
    q("update payouts set status=?, updated=? where id=? and status='processing'", [$st, now_db(), $o['id']]);
    $p = one('select * from payments where id=?', [$o['payment']]);
    $a = one('select ref from applications where id=?', [$p['app']]); $c = one('select email from users where id=?', [$p['uid']]);
    if ($st === 'paid') {
        q("update payments set status='refunded', note=?, updated=? where id=?", [mb_substr('Remboursé via ' . (GW_NAMES[$o['provider']] ?? $o['provider']) . " ({$o['provider_ref']}). {$o['note']}", 0, 300), now_db(), $p['id']]);
        mail_to($c['email'], 'Campus Monde — remboursement des frais de dossier', 'Nous vous avons remboursé ' . money((int)$o['amount'], $o['currency']) . ' sur votre compte Mobile Money (' . payout_public($o)['phone'] . ") pour le dossier {$a['ref']}. Référence : {$o['ref']}.");
        q('insert into audit(at,usr,action,target) values(?,?,?,?)', [now_db(), $o['by_user'], "Remboursement versé ({$o['ref']}, " . money((int)$o['amount'], $o['currency']) . ')', $a['ref']]);
    } else {
        q("update payments set note=?, updated=? where id=?", [mb_substr("Remboursement {$o['ref']} échoué : à refaire.", 0, 300), now_db(), $p['id']]);
        q('insert into audit(at,usr,action,target) values(?,?,?,?)', [now_db(), $o['by_user'], "Remboursement échoué ({$o['ref']})", $a['ref']]);
    }
}
// Interroge le prestataire au plus une fois toutes les 20 secondes par décaissement
function payout_refresh(array $o): array {
    if ($o['status'] !== 'processing' || strtotime($o['updated'] . ' UTC') > time() - 20) return $o;
    q('update payouts set updated=? where id=?', [now_db(), $o['id']]);
    try { $st = $o['provider'] === 'digitwace' ? dw_payout_check($o) : 'pending'; }
    catch (RuntimeException $e) { logline('[paiement] suivi du décaissement ' . $o['ref'] . ' impossible : ' . $e->getMessage()); $st = 'pending'; }
    if ($st !== 'pending') payout_settle($o, $st);
    return one('select * from payouts where id=?', [$o['id']]);
}

// Passe un paiement à « payé » ou « échoué » (une seule fois) et prévient le candidat.
function pay_settle(array $p, string $status, string $by = ''): void {
    if ($p['status'] !== 'pending' || !in_array($status, ['paid', 'failed'], true)) return;
    q('update payments set status=?, updated=?, paid_at=? where id=? and status=\'pending\'', [$status, now_db(), $status === 'paid' ? now_db() : null, $p['id']]);
    $a = one('select ref,uid from applications where id=?', [$p['app']]);
    $c = one('select email from users where id=?', [$p['uid']]);
    $m = PAY_METHODS[$p['method']]['fr'] ?? $p['method'];
    if ($status === 'paid') {
        mail_to($c['email'], 'Campus Monde — paiement reçu', 'Nous avons bien reçu votre paiement de ' . money((int)$p['amount'], $p['currency']) . " ($m) pour le dossier {$a['ref']}. Référence de transaction : {$p['ref']}. Vous pouvez maintenant soumettre votre candidature.");
        notify_team("Paiement reçu : {$a['ref']}", 'Frais de dossier payés : ' . money((int)$p['amount'], $p['currency']) . " ($m) pour le dossier {$a['ref']} ({$c['email']}). Référence : {$p['ref']}.");
        q('insert into audit(at,usr,action,target) values(?,?,?,?)', [now_db(), $by ?: $c['email'], "Paiement reçu ({$m}, " . money((int)$p['amount'], $p['currency']) . ", {$p['ref']})", $a['ref']]);
    } else {
        mail_to($c['email'], 'Campus Monde — paiement non abouti', "Le paiement {$p['ref']} pour le dossier {$a['ref']} n'a pas abouti. Aucun montant n'a été débité. Vous pouvez réessayer depuis votre espace étudiant.");
        q('insert into audit(at,usr,action,target) values(?,?,?,?)', [now_db(), $by ?: $c['email'], "Paiement échoué ({$m}, {$p['ref']})", $a['ref']]);
    }
}
