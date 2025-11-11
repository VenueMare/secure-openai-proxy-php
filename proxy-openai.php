<?php
declare(strict_types=1);

const SECRET_TOKEN = '2d3787b67bjsajhsasuashwsuwhsiuwsouishwiushwquhswqposhwqsoh';

// Modelle, die direkt erlaubt sind (exakt)
$ALLOWED_MODELS_EXACT = [
    'gpt-5',           // NEU
     'gpt-4o-mini',
  'gpt-4o-mini-2024-07-18',
  'gpt-4o',
  'o4',           // "GPT‑4.5"
  'o4-mini',
  'gpt-4.1',
  'gpt-4.1-mini',
];

// Präfixe, die erlaubt sind (z. B. zukünftige Versionen gpt-4o-2024-xx)
$ALLOWED_MODEL_PREFIXES = [
  'gpt-4o',
  'o4',
  'gpt-4.1',
];

// Marketing-/Aliasnamen -> echte OpenAI-IDs
$MODEL_ALIASES = [
  'gpt-4.5' => 'o4',
  'gpt-4'   => 'gpt-4o',
];

////////////////////////////////////////////////////////////////////////
// Guard: nur POST + Token
////////////////////////////////////////////////////////////////////////

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  header('Allow: POST');
  header('Content-Type: text/plain; charset=utf-8');
  echo 'Method Not Allowed. Use POST with ?t=YOUR_TOKEN.';
  exit;
}

$token = $_GET['t'] ?? '';
if (!hash_equals(SECRET_TOKEN, $token)) {
  http_response_code(403);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Forbidden');
}

// Size-Limit (ca. 200 KB)
$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > 200000) {
  http_response_code(413);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Payload Too Large');
}

////////////////////////////////////////////////////////////////////////
// Request parsen
////////////////////////////////////////////////////////////////////////

$raw = file_get_contents('php://input') ?: '';
$req = json_decode($raw, true);
if (!is_array($req)) {
  http_response_code(400);
  header('Content-Type: text/plain; charset=utf-8');
  exit('Bad JSON');
}

// Model auflösen (+ Aliase)
if (!isset($req['model'])) {
  // Server-Default: defensiv auf mini setzen – der Client übergibt üblicherweise gezielt sein Modell.
  $req['model'] = 'gpt-4o-mini';
}
$model = (string)$req['model'];
if (isset($MODEL_ALIASES[$model])) {
  $model = $MODEL_ALIASES[$model];
  $req['model'] = $model;
}

// Allowlist-Check: exakt oder per Präfix
$allowed = in_array($model, $ALLOWED_MODELS_EXACT, true);
if (!$allowed) {
  foreach ($ALLOWED_MODEL_PREFIXES as $pfx) {
    if (strncmp($model, $pfx, strlen($pfx)) === 0) {
      $allowed = true;
      break;
    }
  }
}
if (!$allowed) {
  http_response_code(400);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode(['error' => "Model not allowed: $model"], JSON_UNESCAPED_UNICODE);
  exit;
}

////////////////////////////////////////////////////////////////////////
// Upstream Key / Header
////////////////////////////////////////////////////////////////////////

$apiKey = getenv('OPENAI_API_KEY') ?: ($_ENV['OPENAI_API_KEY'] ?? '');
if ($apiKey === '') {
  $keyFile = __DIR__ . DIRECTORY_SEPARATOR . 'openai.key';
  if (is_readable($keyFile)) {
    $apiKey = trim((string)file_get_contents($keyFile));
  }
}
if ($apiKey === '') {
  http_response_code(500);
  header('X-Proxy-Diag: missing-api-key');
  header('Content-Type: text/plain; charset=utf-8');
  exit('Server key not configured');
}

$org = getenv('OPENAI_ORG') ?: ($_ENV['OPENAI_ORG'] ?? '');
$project = getenv('OPENAI_PROJECT') ?: ($_ENV['OPENAI_PROJECT'] ?? '');

////////////////////////////////////////////////////////////////////////
// Endpoint-Entscheidung (Chat vs Responses)
////////////////////////////////////////////////////////////////////////

$endpoint = 'chat.completions';
$mode = 'chat';

// Responses-Heuristik
$isResponsesLike = isset($req['input']) || isset($req['modalities']) || isset($req['max_output_tokens']);

if (isset($req['messages'])) {
  $endpoint = 'chat.completions';
  $mode = 'chat';
} elseif ($isResponsesLike) {
  $endpoint = 'responses';
  $mode = 'responses';
} else {
  // Einfache Konvertierung prompt/text -> messages
  if (isset($req['prompt'])) {
    $req['messages'] = [['role' => 'user', 'content' => (string)$req['prompt']]];
    unset($req['prompt']);
    $endpoint = 'chat.completions';
    $mode = 'chat';
  } elseif (isset($req['text'])) {
    $req['messages'] = [['role' => 'user', 'content' => (string)$req['text']]];
    unset($req['text']);
    $endpoint = 'chat.completions';
    $mode = 'chat';
  } else {
    $endpoint = 'responses';
    $mode = 'responses';
  }
}

// Token-Felder mappen
if ($mode === 'chat') {
  if (!isset($req['max_tokens']) && isset($req['max_output_tokens'])) {
    $req['max_tokens'] = (int)$req['max_output_tokens'];
    unset($req['max_output_tokens']);
  }
} else {
  if (!isset($req['max_output_tokens']) && isset($req['max_tokens'])) {
    $req['max_output_tokens'] = (int)$req['max_tokens'];
    unset($req['max_tokens']);
  }
}

////////////////////////////////////////////////////////////////////////
// Upstream Call Helper
////////////////////////////////////////////////////////////////////////

function call_openai(string $endpoint, array $payload, string $apiKey, string $org, string $project): array {
  $url = 'https://api.openai.com/v1/' . $endpoint;

  $headers = [
    'Authorization: Bearer ' . $apiKey,
    'Content-Type: application/json',
  ];
  if ($org !== '')     { $headers[] = 'OpenAI-Organization: ' . $org; }
  if ($project !== '') { $headers[] = 'OpenAI-Project: ' . $project; }

  $ch = curl_init($url);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 60,
  ]);

  $resBody = curl_exec($ch);
  $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) ?: 502;
  $err = curl_error($ch);
  curl_close($ch);

  return [$code, $resBody, $err];
}

////////////////////////////////////////////////////////////////////////
// Request ausführen (+ o4->gpt-4o Fallback bei model_not_found)
////////////////////////////////////////////////////////////////////////

[$code, $resBody, $err] = call_openai($endpoint, $req, $apiKey, $org, $project);

$rewrite = '';
if (!($code >= 200 && $code < 300)) {
  // Versuche JSON zu lesen um "model_not_found" zu erkennen
  $errJson = null;
  if (is_string($resBody) && $resBody !== '') {
    $tmp = json_decode($resBody, true);
    if (is_array($tmp)) { $errJson = $tmp; }
  }

  // Auto-Fallback: o4 → gpt-4o (einmalig)
  if ($model === 'o4' && is_array($errJson)) {
    $errCode = $errJson['error']['code'] ?? '';
    $errType = $errJson['error']['type'] ?? '';
    $param   = $errJson['error']['param'] ?? '';
    if ($errCode === 'model_not_found' || $errType === 'invalid_request_error' && $param === 'model') {
      $reqRetry = $req;
      $reqRetry['model'] = 'gpt-4o';
      $rewrite = 'o4->gpt-4o';
      [$code, $resBody, $err] = call_openai($endpoint, $reqRetry, $apiKey, $org, $project);
    }
  }

  // Optional: zweiter Fallback gpt-4o → gpt-4o-mini (sehr selten nötig)
  if (!($code >= 200 && $code < 300) && $model !== 'gpt-4o-mini') {
    $errJson2 = null;
    if (is_string($resBody) && $resBody !== '') {
      $tmp2 = json_decode($resBody, true);
      if (is_array($tmp2)) { $errJson2 = $tmp2; }
    }
    $isModelNotFound = is_array($errJson2) && (($errJson2['error']['code'] ?? '') === 'model_not_found' || (($errJson2['error']['type'] ?? '') === 'invalid_request_error' && ($errJson2['error']['param'] ?? '') === 'model'));
    if ($isModelNotFound) {
      $reqRetry2 = $req;
      $reqRetry2['model'] = 'gpt-4o-mini';
      $rewrite = ($rewrite ? $rewrite . ',' : '') . $model . '->gpt-4o-mini';
      [$code, $resBody, $err] = call_openai($endpoint, $reqRetry2, $apiKey, $org, $project);
    }
  }
}

////////////////////////////////////////////////////////////////////////
//// Antwort an Client
////////////////////////////////////////////////////////////////////////

http_response_code($code);
header('Content-Type: application/json; charset=utf-8');
header('X-Proxy-Mode: ' . $mode);
header('X-Proxy-Model: ' . $model);
if ($rewrite !== '') {
  header('X-Proxy-Model-Rewrite: ' . $rewrite);
}
header('X-Proxy-Upstream-Status: ' . $code);

if ($resBody && $code >= 200 && $code < 600) {
  echo $resBody;
} else {
  echo json_encode(['error' => $err ?: 'upstream failure'], JSON_UNESCAPED_UNICODE);
}
