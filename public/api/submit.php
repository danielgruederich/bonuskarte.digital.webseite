<?php
/**
 * Boomerang Card Creation Endpoint
 * Receives form data, creates a Boomerang customer + demo card, returns install links.
 */


header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://bonuskarte.digital');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$body = json_decode(file_get_contents('php://input'), true);
if (!$body) {
    http_response_code(400);
    echo json_encode(['error' => 'Ungültige Anfrage']);
    exit;
}

// ── Config ───────────────────────────────────────────────────────────────────
// Secrets liegen AUSSERHALB des Webroots in bonuskarte-secrets.php und werden
// beim Deploy nicht überschrieben. Vorlage: bonuskarte-secrets.example.php im
// Repo-Root. Keys gehören niemals in dieses (öffentliche) Repo.
$secretsFile = null;
foreach ([dirname(__DIR__, 2), dirname(__DIR__, 3)] as $dir) {
    if (is_file($dir . '/bonuskarte-secrets.php')) {
        $secretsFile = $dir . '/bonuskarte-secrets.php';
        break;
    }
}
if ($secretsFile === null) {
    http_response_code(500);
    echo json_encode(['error' => 'Serverkonfiguration unvollständig (Secrets-Datei fehlt)']);
    exit;
}
$secrets = require $secretsFile;

define('BOOMERANG_API_KEY',   $secrets['boomerang_api_key']   ?? '');
// Demo-Karten der Nischen laufen im Sub-Account 287445 (demo.bonuskarte.digital).
// Döner bleibt bewusst im bisherigen Agentur-Konto (Daniel, 04.12.2026).
define('BOOMERANG_DEMO_API_KEY', $secrets['boomerang_demo_api_key'] ?? '');
define('SALESFLARE_API_KEY',  $secrets['salesflare_api_key']  ?? '');
// Telegram Lead-Alert (eigener Bot @bonuskarte_leads_bot)
define('TELEGRAM_BOT_TOKEN',  $secrets['telegram_bot_token']  ?? '');
define('TELEGRAM_CHAT_ID',    $secrets['telegram_chat_id']    ?? '');
// Google Sheets Logging — Apps Script Web App URL
define('SHEETS_WEBHOOK_URL',  $secrets['sheets_webhook_url']  ?? '');
// MailerCloud Transactional Email
define('MAILERCLOUD_API_KEY', $secrets['mailercloud_api_key'] ?? '');

const BOOMERANG_BASE   = 'https://api.digitalwallet.cards';
const SALESFLARE_BASE  = 'https://api.salesflare.com';
const MAILERCLOUD_BASE = 'https://email-api.mailercloud.com';

// Altkonto (fuerte.digital, 4061) — nur noch Döner.
const OLD_TEMPLATE_IDS = [
    'cafe'       => 1046392,
    'doener'     => 1115375,
    'pizza'      => 1115406,
    'restaurant' => 1115409,
    'eiscafe'    => 1060441,
    'baeckerei'  => 1115411,
    'friseur'    => 1115412,
    'fitnessstudio' => 1115413,
    'yoga'          => 1115414,
    'blumenladen'   => 1115415,
];
const OLD_TEMPLATE_FALLBACK = 1046392;

// Demo-Sub-Account 287445 (demo.bonuskarte.digital) — 1:1-Kopien vom 04.12.2026.
const DEMO_TEMPLATE_IDS = [
    'cafe'       => 1415436,
    'pizza'      => 1415437,
    'restaurant' => 1415438,
    'baeckerei'  => 1415439,
    'friseur'    => 1415440,
    'fitnessstudio' => 1415441,
    'yoga'          => 1415442,
    'blumenladen'   => 1415443,
    'eiscafe'       => 1415444,
];
const DEMO_TEMPLATE_FALLBACK = 1415436;

// ── Extract fields ────────────────────────────────────────────────────────────
$firstName = trim($body['vorname']   ?? $body['firstName'] ?? '');
$surname   = trim($body['nachname']  ?? $body['surname']   ?? '');
$business  = trim($body['business']  ?? $body['ladenname'] ?? '');
$instagram = ltrim(trim($body['instagram'] ?? ''), '@');
$email     = trim($body['email']     ?? '');
$phone     = trim($body['telefon']   ?? $body['phone']     ?? '');
$kontakt   = trim($body['kontakt']   ?? ''); // LeadFormDoener combined field
$niche     = strtolower(trim($body['niche'] ?? 'cafe'));
$utm       = $body['utm'] ?? [];
$mode      = strtolower(trim($body['mode'] ?? 'standard'));
$source    = strtolower(trim($body['source'] ?? ''));
$reqCity      = strtolower(trim($body['city'] ?? ''));
$bookingType  = strtolower(trim($body['booking_type'] ?? ''));

// Normalize display names to template keys
$nicheAliases = [
    'café'      => 'cafe',
    'cafés'     => 'cafe',
    'cafes'     => 'cafe',
    'pizzeria'  => 'pizza',
    'döner'     => 'doener',
    'doner'     => 'doener',
];
$niche = $nicheAliases[$niche] ?? $niche;

// LeadFormDoener: kontakt is either phone or email
if ($kontakt && !$email && !$phone) {
    if (strpos($kontakt, '@') !== false) {
        $email = $kontakt;
    } else {
        $phone = $kontakt;
    }
}

// LeadFormDoener: ladenname is the business, use it as firstName if no vorname
if (!$firstName && $business) {
    $firstName = $business;
}

// Telefon → E.164 (DE-aware), damit Boomerang/CRM Land + Format korrekt erkennen.
// Ohne das wird "0173…" roh gespeichert und als "+0173…" ohne Land angezeigt.
$phone = normalizePhoneE164De($phone);

// ── Validate ──────────────────────────────────────────────────────────────────
if (!$firstName) {
    http_response_code(400);
    echo json_encode(['error' => 'Name ist erforderlich']);
    exit;
}
if (!$email && !$phone) {
    http_response_code(400);
    echo json_encode(['error' => 'E-Mail oder Telefon ist erforderlich']);
    exit;
}

// ── Generic API helper ────────────────────────────────────────────────────────
function apiRequest(string $method, string $baseUrl, string $path, array $headers, array $data = []): array
{
    $ch = curl_init($baseUrl . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 15,
    ]);
    if ($data) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
    }
    $raw      = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $httpCode, 'body' => json_decode($raw, true)];
}

// ── Boomerang API helper ──────────────────────────────────────────────────────
function boomerang(string $method, string $path, array $data = [], ?string $apiKey = null): array
{
    return apiRequest($method, BOOMERANG_BASE, $path, [
        'Content-Type: application/json',
        'X-API-Key: ' . ($apiKey ?? BOOMERANG_API_KEY),
    ], $data);
}

// ── Salesflare API helper ─────────────────────────────────────────────────────
function salesflare(string $method, string $path, array $data = []): array
{
    return apiRequest($method, SALESFLARE_BASE, $path, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . SALESFLARE_API_KEY,
    ], $data);
}

// ── Salesflare Dubletten-Schutz ───────────────────────────────────────────────
// Jede Anfrage legte bisher blind Account + Kontakt + Opportunity an (21.09.2026:
// Alev zweimal innerhalb von zwei Minuten → "@alev.masterofhair (1)"). Jetzt wird
// der Account exakt über seinen Namen gesucht und wiederverwendet; Kontakt und
// Opportunity entstehen nur, wenn der Account noch keine hat bzw. keine offene.
function salesflareFindOrCreateAccount(array $accountPayload): array
{
    $name = (string) ($accountPayload['name'] ?? '');
    if ($name !== '') {
        $found = salesflare('GET', '/accounts?name=' . rawurlencode($name) . '&limit=1');
        $id    = $found['body'][0]['id'] ?? null;
        if ($id) {
            return [(int) $id, true];
        }
    }
    $created = salesflare('POST', '/accounts', $accountPayload);
    $id      = $created['body']['id'] ?? null;
    return [$id ? (int) $id : null, false];
}

function salesflareAccountHasContact(?int $accountId): bool
{
    if (!$accountId) {
        return false;
    }
    $res = salesflare('GET', '/contacts?account=' . $accountId . '&limit=1');
    return !empty($res['body'][0]['id']);
}

function salesflareAccountHasOpenOpportunity(?int $accountId): bool
{
    if (!$accountId) {
        return false;
    }
    $res = salesflare('GET', '/opportunities?account=' . $accountId . '&limit=50');
    foreach ($res['body'] ?? [] as $opp) {
        $stage = strtolower((string) ($opp['stage']['name'] ?? ''));
        if ($stage !== 'won' && $stage !== 'lost') {
            return true;
        }
    }
    return false;
}

// ── Salesflare lead recorder ──────────────────────────────────────────────────
// Speichert Account + Kontakt + Opportunity. Läuft VOR Boomerang, damit ein Fehler
// bei der Demo-Karten-Erstellung den Lead nie mehr verschluckt. Fehler hier
// blockieren die Antwort nie (try/catch, fire & forget).
function recordSalesflareLead(
    string $firstName,
    string $instagram,
    string $phone,
    string $niche,
    string $mode,
    string $source,
    string $reqCity,
    array $utm,
    string $bookingType = ''
) {
    try {
        // Extract city/veedel/niche from utm_campaign (e.g. "koeln-nippes-cafes")
        $utmCampaign   = $utm['utm_campaign'] ?? '';
        $pathParts     = explode('-', $utmCampaign);
        $leadCity      = $pathParts[0] ?? 'unbekannt';
        $leadPage      = str_replace('-', '/', $utmCampaign); // koeln/nippes/cafes
        $baseTags = ['online', $niche, $leadCity, $utmCampaign];
        if ($bookingType) {
            $baseTags[] = 'termin-' . $bookingType;
        }
        if ($mode === 'gruender') {
            $baseTags[] = 'gruender-100';
            $baseTags[] = 'lifetime-100eur';
            if ($reqCity) {
                $baseTags[] = $reqCity;
            }
            if ($source === 'gruender_walkin') {
                $baseTags[] = 'walkin';
            }
        }
        $tags          = array_values(array_filter($baseTags));
        $instagramUrl  = $instagram ? 'https://www.instagram.com/' . $instagram : null;
        $nicheLabels   = ['cafe' => 'Café', 'doener' => 'Döner', 'pizza' => 'Pizza', 'restaurant' => 'Restaurant', 'eiscafe' => 'Eiscafé', 'baeckerei' => 'Bäckerei', 'friseur' => 'Friseur', 'fitnessstudio' => 'Fitnessstudio', 'yoga' => 'Yoga-Studio', 'blumenladen' => 'Blumenladen'];
        $nicheLabel    = $nicheLabels[$niche] ?? $niche;

        // ── Account (the business) ──────────────────────────────────────────────
        $accountPayload = [
            'name' => $instagram ? '@' . $instagram : $firstName,
            'tags' => $tags,
        ];
        if ($phone && $instagramUrl) {
            $accountPayload['phone_numbers']   = [['number' => $phone, 'type' => 'mobile']];
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        } elseif ($phone) {
            $accountPayload['phone_numbers'] = [['number' => $phone, 'type' => 'mobile']];
        } elseif ($instagramUrl) {
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        }

        [$accountId, $accountExisted] = salesflareFindOrCreateAccount($accountPayload);

        // ── Contact (the person) ────────────────────────────────────────────────
        $contactPayload = [
            'firstname' => $firstName,
            'tags'      => $tags,
        ];
        if ($phone) {
            $contactPayload['phone_numbers'] = [['number' => $phone, 'type' => 'mobile']];
        }
        if ($instagramUrl) {
            $contactPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        }
        if ($accountId) {
            $contactPayload['account'] = $accountId;
        }

        if (!$accountExisted || !salesflareAccountHasContact($accountId)) {
            salesflare('POST', '/contacts', $contactPayload);
        }

        // ── Opportunity ─────────────────────────────────────────────────────────
        if ($accountId && !salesflareAccountHasOpenOpportunity($accountId)) {
            salesflare('POST', '/opportunities', [
                'name'    => $nicheLabel . ' · @' . ($instagram ?: $firstName) . ' · /' . $leadPage,
                'account' => $accountId,
                'tags'    => $tags,
            ]);
        }
    } catch (\Throwable $e) {
        // Salesflare failure never blocks the main response
    }
}

// ── Telegram Lead-Alert ───────────────────────────────────────────────────────
// Pingt sofort bei jedem Lead mit Name + Nummer + Nische + fertigem wa.me-Link,
// damit das Follow-up in einem Tap passieren kann. Fire & forget, blockiert nie.
function notifyTelegramLead(
    string $firstName,
    string $phone,
    string $email,
    string $instagram,
    string $niche,
    string $mode,
    array $utm,
    string $context = 'demo'
) {
    if (!TELEGRAM_BOT_TOKEN || !TELEGRAM_CHAT_ID) {
        return;
    }
    try {
        $utmCampaign = $utm['utm_campaign'] ?? '';
        $leadPage    = $utmCampaign ? '/' . str_replace('-', '/', $utmCampaign) : '';
        $nicheLabels = ['cafe' => 'Café', 'doener' => 'Döner', 'pizza' => 'Pizza', 'restaurant' => 'Restaurant', 'eiscafe' => 'Eiscafé', 'baeckerei' => 'Bäckerei', 'friseur' => 'Friseur', 'fitnessstudio' => 'Fitnessstudio', 'yoga' => 'Yoga-Studio', 'blumenladen' => 'Blumenladen'];
        $nicheLabel  = $nicheLabels[$niche] ?? $niche;

        // wa.me-Link aus der Telefonnummer bauen (deutsche Nummern: führende 0 → 49)
        $waLink = '';
        if ($phone) {
            $digits = preg_replace('/\D+/', '', $phone);
            if (strpos($digits, '0') === 0) {
                $digits = '49' . substr($digits, 1);
            }
            if ($digits) {
                $greeting = $context === 'ebook'
                    ? "Hallo {$firstName}, hier ist Daniel von bonuskarte.digital 👋 Danke, dass du dir den Café-Leitfaden geladen hast! Wenn du magst, zeige ich dir in 10 Minuten, wie deine eigene Wallet-Karte aussehen würde."
                    : "Hallo {$firstName}, hier ist Daniel von bonuskarte.digital 👋 Danke, dass du dir eine Demo-Karte erstellt hast! Wann passt dir ein kurzer Call?";
                $waLink = 'https://wa.me/' . $digits . '?text=' . rawurlencode($greeting);
            }
        }

        $ctxBadge = $context === 'ebook' ? ' · 📖 E-Book' : ($mode === 'gruender' ? ' · Gründer' : '');
        $lines   = [];
        $lines[] = '🎯 <b>Neuer Lead</b> — ' . htmlspecialchars($nicheLabel) . $ctxBadge;
        $lines[] = '👤 ' . htmlspecialchars($firstName);
        $lines[] = '📱 ' . ($phone ? htmlspecialchars($phone) : '—');
        if ($email)     $lines[] = '✉️ ' . htmlspecialchars($email);
        if ($instagram) $lines[] = '📷 @' . htmlspecialchars($instagram);
        if ($leadPage)  $lines[] = '🔗 ' . htmlspecialchars($leadPage);
        if ($waLink)    $lines[] = "\n<a href=\"" . htmlspecialchars($waLink) . "\">📲 Auf WhatsApp antworten</a>";

        apiRequest('POST', 'https://api.telegram.org', '/bot' . TELEGRAM_BOT_TOKEN . '/sendMessage', [
            'Content-Type: application/json',
        ], [
            'chat_id'                  => TELEGRAM_CHAT_ID,
            'text'                     => implode("\n", $lines),
            'parse_mode'               => 'HTML',
            'disable_web_page_preview' => true,
        ]);
    } catch (\Throwable $e) {
        // Telegram failure never blocks the main response
    }
}

// ── Google Sheets Logging ─────────────────────────────────────────────────────
// Fire & forget — Fehler blockieren nie die Hauptantwort.
function logToSheets(string $vorname, string $telefon, string $email, string $instagram, string $niche, string $city, string $page, string $mode) {
    if (!SHEETS_WEBHOOK_URL) return;
    try {
        $ch = curl_init(SHEETS_WEBHOOK_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode(compact('vorname', 'telefon', 'email', 'instagram', 'niche', 'city', 'page', 'mode')),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 5,
        ]);
        curl_exec($ch);
        curl_close($ch);
    } catch (\Throwable $e) {}
}

// ── MailerCloud Transactional Email ──────────────────────────────────────────
// Sendet die Ebook-Bestätigungsmail mit Download-Button. Fire & forget.
function sendEbookMail(string $firstName, string $email, string $pdfUrl) {
    if (!$email || !MAILERCLOUD_API_KEY || MAILERCLOUD_API_KEY === 'DEIN_MAILERCLOUD_API_KEY_HIER') return;
    try {
        $name   = $firstName ? htmlspecialchars($firstName) : '';
        $safePdf = htmlspecialchars($pdfUrl);
        $html = '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
              . '<body style="margin:0;padding:0;background:#EEEBE4;font-family:\'Helvetica Neue\',Arial,sans-serif;">'
              . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#EEEBE4;padding:32px 16px;"><tr><td align="center">'
              . '<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;border-collapse:collapse;">'
              // Header
              . '<tr><td style="background:#0E0B09;padding:18px 32px;">'
              . '<p style="margin:0;font-size:10px;font-weight:700;letter-spacing:0.35em;text-transform:uppercase;color:#F25C24;">BONUSKARTE.DIGITAL</p>'
              . '</td></tr>'
              // Hero stat block
              . '<tr><td style="background:#1A1410;padding:40px 32px 28px;border-bottom:1px solid rgba(246,241,232,0.06);">'
              . '<p style="margin:0 0 4px;font-size:80px;font-weight:900;color:#F25C24;line-height:1;letter-spacing:-0.04em;">73%</p>'
              . '<p style="margin:0 0 20px;font-size:18px;font-weight:700;color:#F6F1E8;line-height:1.35;">der Erstbesucher kommen nie wieder.<br><span style="color:rgba(246,241,232,0.55);font-weight:400;font-size:15px;">Dein Leitfaden zeigt dir, wie du das &auml;nderst.</span></p>'
              . '</td></tr>'
              // Teaser bullets
              . '<tr><td style="background:#1A1410;padding:28px 32px 32px;">'
              . '<p style="margin:0 0 18px;font-size:11px;font-weight:700;letter-spacing:0.2em;text-transform:uppercase;color:rgba(246,241,232,0.35);">Was dich erwartet</p>'
              . '<table cellpadding="0" cellspacing="0" width="100%">'
              . '<tr><td style="padding:0 0 12px 0;"><table cellpadding="0" cellspacing="0"><tr>'
              . '<td style="padding-right:12px;vertical-align:top;color:#F25C24;font-size:16px;font-weight:700;line-height:1.4;">&#8594;</td>'
              . '<td style="font-size:14px;line-height:1.6;color:rgba(246,241,232,0.75);">Warum Rabatt-Aktionen Stammkunden kosten statt bringen &mdash; und was wirklich wirkt</td>'
              . '</tr></table></td></tr>'
              . '<tr><td style="padding:0 0 12px 0;"><table cellpadding="0" cellspacing="0"><tr>'
              . '<td style="padding-right:12px;vertical-align:top;color:#F25C24;font-size:16px;font-weight:700;line-height:1.4;">&#8594;</td>'
              . '<td style="font-size:14px;line-height:1.6;color:rgba(246,241,232,0.75);">Die 7 Kartentypen im Vergleich: Welche f&uuml;r deinen Betrieb sofort mehr Besuche bringt</td>'
              . '</tr></table></td></tr>'
              . '<tr><td style="padding:0 0 28px 0;"><table cellpadding="0" cellspacing="0"><tr>'
              . '<td style="padding-right:12px;vertical-align:top;color:#F25C24;font-size:16px;font-weight:700;line-height:1.4;">&#8594;</td>'
              . '<td style="font-size:14px;line-height:1.6;color:rgba(246,241,232,0.75);">In 15 Minuten live: kein App-Download, kein QR-Chaos, kein IT-Aufwand</td>'
              . '</tr></table></td></tr>'
              . '</table>'
              . '<table cellpadding="0" cellspacing="0"><tr><td style="background:#F25C24;">'
              . '<a href="' . $safePdf . '" style="display:inline-block;color:#000;font-size:11px;font-weight:800;letter-spacing:0.22em;text-transform:uppercase;text-decoration:none;padding:16px 36px;">LEITFADEN LESEN &#8594;</a>'
              . '</td></tr></table>'
              . '</td></tr>'
              // Footer
              . '<tr><td style="background:#0E0B09;padding:18px 32px;">'
              . '<p style="margin:0;font-size:11px;color:rgba(246,241,232,0.25);line-height:1.7;">Du erh&auml;ltst diese Mail, weil du den Leitfaden auf bonuskarte.digital angefordert hast. &middot; bonuskarte.digital &middot; S&uuml;lzburgstr. 234 &middot; 50937 K&ouml;ln</p>'
              . '</td></tr>'
              . '</table>'
              . '</td></tr></table>'
              . '</body></html>';

        apiRequest('POST', MAILERCLOUD_BASE, '/email', [
            'Authorization: ' . MAILERCLOUD_API_KEY,
            'Content-Type: application/json',
        ], [
            'version' => '1.0',
            'email' => [
                'from'      => 'noreply@bonuskarte.digital',
                'fromName'  => 'bonuskarte.digital',
                'subject'   => 'Dein Stammkunden-Leitfaden ist da' . ($firstName ? ', ' . $firstName : '') . '!',
                'html'      => $html,
                'recipients' => ['to' => [['name' => $firstName ?: 'Hallo', 'email' => $email]]],
            ],
            'metadata' => [
                'campaignType' => 'TRANSACTIONAL',
                'messageId'    => uniqid('ebook-', true),
            ],
        ]);
    } catch (\Throwable $e) {
        // Mail-Fehler blockiert nie die Hauptantwort
    }
}

// ── E-Book lead path (Leitfaden-Download, Salesflare only) ────────────────────
// Gated Download: Name + Handynummer (+ Instagram). Legt Lead in Salesflare an,
// pingt Telegram und gibt success zurück — keine Boomerang-Karte. Der Frontend-
// Erfolgsschritt schaltet danach den PDF-Download frei.
if (($body['mode'] ?? '') === 'ebook') {
    $utmCampaign  = $utm['utm_campaign'] ?? '';
    $ebookTag     = trim($body['ebook'] ?? 'leitfaden-cafes-koeln');
    $tags         = array_values(array_filter(['ebook', $ebookTag, $niche ?: 'cafe', $reqCity, $utmCampaign]));
    $instagramUrl = $instagram ? 'https://www.instagram.com/' . $instagram : null;

    try {
        // Account (das Geschäft)
        $accountPayload = ['name' => $instagram ? '@' . $instagram : $firstName, 'tags' => $tags];
        if ($phone && $instagramUrl) {
            $accountPayload['phone_numbers']   = [['number' => $phone, 'type' => 'mobile']];
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        } elseif ($phone) {
            $accountPayload['phone_numbers'] = [['number' => $phone, 'type' => 'mobile']];
        } elseif ($instagramUrl) {
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        }
        [$accountId, $accountExisted] = salesflareFindOrCreateAccount($accountPayload);

        // Contact (die Person)
        $contactPayload = ['firstname' => $firstName, 'tags' => $tags];
        if ($email)        $contactPayload['email']           = $email;
        if ($phone)        $contactPayload['phone_numbers']   = [['number' => $phone, 'type' => 'mobile']];
        if ($instagramUrl) $contactPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        if ($accountId)    $contactPayload['account']          = $accountId;
        if (!$accountExisted || !salesflareAccountHasContact($accountId)) {
            salesflare('POST', '/contacts', $contactPayload);
        }

        // Opportunity
        if ($accountId && !salesflareAccountHasOpenOpportunity($accountId)) {
            salesflare('POST', '/opportunities', [
                'name'    => 'E-Book · Café-Leitfaden Köln · @' . ($instagram ?: $firstName),
                'account' => $accountId,
                'tags'    => $tags,
            ]);
        }
    } catch (\Throwable $e) {
        // Salesflare-Fehler blockiert die Antwort nie
    }

    notifyTelegramLead($firstName, $phone, $email, $instagram, $niche ?: 'cafe', $mode, $utm, 'ebook');
    logToSheets($firstName, $phone, $email, $instagram, $niche ?: 'cafe', $reqCity, $body['ebook'] ?? 'leitfaden-koeln', 'ebook');
    sendEbookMail($firstName, $email, 'https://bonuskarte.digital/downloads/leitfaden-stammkunden-cafes-koeln.pdf');

    echo json_encode(['success' => true]);
    exit;
}

// ── FR / lead-only path (skip Boomerang, record in Salesflare only) ───────────
if (($body['mode'] ?? '') === 'lead' || ($body['lang'] ?? '') === 'fr') {
    $arrLabel    = trim($body['arr'] ?? '');
    $utmCampaign = $utm['utm_campaign'] ?? '';
    $utmSource   = $utm['utm_source']   ?? 'bonuskarte.digital';
    $tags        = array_values(array_filter(['paris', 'lead-fr', $niche, $utmCampaign]));
    $instagramUrl = $instagram ? 'https://www.instagram.com/' . $instagram : null;
    $nicheLabels  = ['boulangerie' => 'Boulangerie', 'cafe' => 'Café', 'restaurant' => 'Restaurant', 'coiffeur' => 'Coiffeur', 'kebab' => 'Kebab', 'pizzeria' => 'Pizzeria', 'glacier' => 'Glacier', 'fleuriste' => 'Fleuriste', 'salle-de-sport' => 'Salle de sport', 'institut-de-beaute' => 'Institut de beauté'];
    $nicheLabel   = $nicheLabels[$niche] ?? $niche;

    try {
        // Account
        $accountPayload = ['name' => $instagram ? '@' . $instagram : $firstName, 'tags' => $tags];
        if ($phone && $instagramUrl) {
            $accountPayload['phone_numbers']   = [['number' => $phone, 'type' => 'mobile']];
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        } elseif ($phone) {
            $accountPayload['phone_numbers'] = [['number' => $phone, 'type' => 'mobile']];
        } elseif ($instagramUrl) {
            $accountPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        }
        [$accountId, $accountExisted] = salesflareFindOrCreateAccount($accountPayload);

        // Contact
        $contactPayload = ['firstname' => $firstName, 'tags' => $tags];
        if ($phone)        $contactPayload['phone_numbers']   = [['number' => $phone, 'type' => 'mobile']];
        if ($instagramUrl) $contactPayload['social_profiles'] = [['type' => 'instagram', 'username' => $instagram, 'url' => $instagramUrl]];
        if ($accountId)    $contactPayload['account']          = $accountId;
        if (!$accountExisted || !salesflareAccountHasContact($accountId)) {
            salesflare('POST', '/contacts', $contactPayload);
        }

        // Opportunity
        if ($accountId && !salesflareAccountHasOpenOpportunity($accountId)) {
            $leadPage = str_replace('-', '/', $utmCampaign);
            salesflare('POST', '/opportunities', [
                'name'    => $nicheLabel . ' · ' . ($arrLabel ?: 'Paris') . ' · @' . ($instagram ?: $firstName),
                'account' => $accountId,
                'tags'    => $tags,
            ]);
        }
    } catch (\Throwable $e) {
        // Salesflare failure never blocks the response
    }

    echo json_encode(['success' => true]);
    exit;
}

// ── Step 0: Record lead in Salesflare FIRST (never lost on Boomerang failure) ─
recordSalesflareLead($firstName, $instagram, $phone, $niche, $mode, $source, $reqCity, $utm, $bookingType);
notifyTelegramLead($firstName, $phone, $email, $instagram, $niche, $mode, $utm);
$leadPage = str_replace('-', '/', ($utm['utm_campaign'] ?? ''));
logToSheets($firstName, $phone, $email, $instagram, $niche, $reqCity, $leadPage, $mode ?: 'demo');

// ── Step 1: Create customer ───────────────────────────────────────────────────
// Döner läuft weiter über das Altkonto; alle anderen Nischen über den Demo-Sub-Account.
$isDoener = ($niche === 'doener');
$useDemo  = !$isDoener && BOOMERANG_DEMO_API_KEY !== '';
$apiKey   = $useDemo ? BOOMERANG_DEMO_API_KEY : BOOMERANG_API_KEY;

$customerPayload = ['firstName' => $firstName];
if ($surname)  $customerPayload['surname'] = $surname;
if ($email)    $customerPayload['email']   = $email;
if ($phone)    $customerPayload['phone']   = $phone;

$customerRes = boomerang('POST', '/api/v2/customers', $customerPayload, $apiKey);

// If customer already exists (409), try to find them
if ($customerRes['code'] === 409) {
    $filter = $email ? "?email={$email}" : "?phone={$phone}";
    $findRes = boomerang('GET', '/api/v2/customers' . $filter, [], $apiKey);
    $customerId = $findRes['body']['data'][0]['id'] ?? null;
} elseif ($customerRes['code'] === 201) {
    $customerId = $customerRes['body']['data']['id'] ?? null;
} else {
    $customerId = null;
}

if (!$customerId) {
    http_response_code(500);
    echo json_encode(['error' => 'Kunde konnte nicht angelegt werden']);
    exit;
}

// ── Step 2: Create card ───────────────────────────────────────────────────────
if ($useDemo) {
    $templateId = DEMO_TEMPLATE_IDS[$niche] ?? DEMO_TEMPLATE_FALLBACK;
} else {
    $templateId = OLD_TEMPLATE_IDS[$niche] ?? OLD_TEMPLATE_FALLBACK;
}

$cardRes = boomerang('POST', '/api/v2/cards', [
    'templateId' => $templateId,
    'customerId' => $customerId,
], $apiKey);

if ($cardRes['code'] !== 201 || empty($cardRes['body']['data'])) {
    http_response_code(500);
    echo json_encode(['error' => 'Karte konnte nicht erstellt werden']);
    exit;
}

$card = $cardRes['body']['data'];

// ── UTM helper: append UTM params to a URL ───────────────────────────────────
function appendUtm(string $url, array $utm): string
{
    if (!$url || !$utm) return $url;
    $allowed = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid'];
    $params = array_intersect_key($utm, array_flip($allowed));
    if (!$params) return $url;
    $sep = (strpos($url, '?') !== false) ? '&' : '?';
    return $url . $sep . http_build_query($params);
}

// Append UTM params to all install links
$installLink = isset($card['installLink']) ? appendUtm($card['installLink'], $utm) : null;
$shareLink   = isset($card['shareLink'])   ? appendUtm($card['shareLink'], $utm)   : null;

$directInstallLink = $card['directInstallLink'] ?? null;
if (is_array($directInstallLink)) {
    foreach ($directInstallLink as $key => $link) {
        if (is_string($link)) {
            $directInstallLink[$key] = appendUtm($link, $utm);
        }
    }
}

// ── Respond ───────────────────────────────────────────────────────────────────
echo json_encode([
    'success'           => true,
    'installLink'       => $installLink,
    'shareLink'         => $shareLink,
    'directInstallLink' => $directInstallLink,
    'qrLink'            => $card['qrLink'] ?? null,
]);

// ── Telefon → E.164 (DE-aware) ────────────────────────────────────────────────
// "01737130733" → "+491737130733" · "0049…" → "+49…" · "49…" → "+49…" · "+…" bleibt.
// Ohne Normalisierung zeigt Boomerang die Rohnummer als "+0173…" ohne Landeskennung.
function normalizePhoneE164De(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    $isIntl = (strpos($raw, '+') === 0);
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') return '';
    if ($isIntl)                     return '+' . $digits;              // schon international
    if (strpos($digits, '00') === 0) return '+' . substr($digits, 2);  // 0049… → +49…
    if (strpos($digits, '0')  === 0) return '+49' . substr($digits, 1); // 0173… → +49173…
    if (strpos($digits, '49') === 0) return '+' . $digits;             // 49173… → +49173…
    return '+49' . $digits;                                            // Fallback: DE
}
