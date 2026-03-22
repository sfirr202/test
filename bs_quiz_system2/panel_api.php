<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

const DB_FILE = __DIR__ . '/panel_state.sqlite';
const QUIZ_API_URL = 'https://idservice.jp/bs_birthday/26.03/quiz_manager/api.php?action=list';

const ABLY_API_KEY = 'dhHdPw.p0GOBg:49oGUpRr8fw4nL9MkSb182EE1ttNTpLv89_gUraEDVM';
const ABLY_CHANNEL = 'quiz-monitor';

function jsonResponse(array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function getDb(): SQLite3 {
    $db = new SQLite3(DB_FILE);
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('
        CREATE TABLE IF NOT EXISTS panel_state (
            id INTEGER PRIMARY KEY CHECK (id = 1),
            state_json TEXT NOT NULL,
            version INTEGER NOT NULL DEFAULT 1,
            updated_at TEXT NOT NULL
        )
    ');
    return $db;
}

function fetchQuizList(): array {
    $json = false;

    if (function_exists('curl_init')) {
        $ch = curl_init(QUIZ_API_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPGET => true,
        ]);
        $json = curl_exec($ch);
        curl_close($ch);
    }

    if ($json === false) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 15
            ]
        ]);
        $json = @file_get_contents(QUIZ_API_URL, false, $context);
    }

    if ($json === false || $json === '') {
        return [];
    }

    $decoded = json_decode($json, true);
    if (!is_array($decoded) || empty($decoded['success']) || !isset($decoded['data']) || !is_array($decoded['data'])) {
        return [];
    }

    return $decoded['data'];
}

function buildPanelFromQuiz(int $panelId, int $displayId, ?array $quiz): array {
    return [
        'id' => $panelId,
        'displayId' => $displayId,
        'questionId' => $quiz['id'] ?? null,
        'category' => $quiz['category'] ?? '',
        'question' => $quiz['question_text'] ?? "パネル {$displayId} 番の問題文が未設定です。",
        'answer' => $quiz['answer'] ?? '',
        'explanation' => $quiz['explanation'] ?? '',
        'status' => 'vacant',
        'color' => null,
        'isFlipping' => false
    ];
}

function defaultState(): array {
    $quizList = fetchQuizList();
    $panels = [];

    for ($i = 1; $i <= 25; $i++) {
        $quiz = getQuizByDisplayId($quizList, $i);
        $panels[] = buildPanelFromQuiz($i, $i, $quiz);
    }

    return [
        'panels' => $panels,
        'quizList' => $quizList,
        'nextAvailableId' => 26,
        'showPlaceableCandidates' => false,
        'selectedPanelId' => null,
        'interactionStep' => 0,
        'errorMessage' => '',
        'answerTelop' => '',
        'judgeTelop' => '',
        'judgeTelopType' => '',
        'judgeTelopNonce' => '',
        'scores' => [
            'team01' => 0,
            'team02' => 0,
            'team03' => 0,
            'team04' => 0
        ],
        'buzzer' => [
            'isLocked' => false,
            'winnerTeam' => '',
            'lastPressedAt' => '',
            'teams' => [
                'team01' => ['isOnline' => false, 'isOn' => false, 'color' => '#F25C54'],
                'team02' => ['isOnline' => false, 'isOn' => false, 'color' => '#29C5E3'],
                'team03' => ['isOnline' => false, 'isOn' => false, 'color' => '#76C855'],
                'team04' => ['isOnline' => false, 'isOn' => false, 'color' => '#F4D05B']
            ]
        ],
        'version' => 1,
        'updatedAt' => date('c')
    ];
}

function ensureRow(SQLite3 $db): void {
    $result = $db->querySingle('SELECT COUNT(*) FROM panel_state WHERE id = 1');
    if ((int)$result === 0) {
        $state = defaultState();
        $stmt = $db->prepare('
            INSERT INTO panel_state (id, state_json, version, updated_at)
            VALUES (1, :state_json, :version, :updated_at)
        ');
        $stmt->bindValue(':state_json', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), SQLITE3_TEXT);
        $stmt->bindValue(':version', 1, SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', $state['updatedAt'], SQLITE3_TEXT);
        $stmt->execute();
    }
}

function readState(SQLite3 $db): array {
    ensureRow($db);
    $row = $db->querySingle('SELECT state_json, version, updated_at FROM panel_state WHERE id = 1', true);
    $state = json_decode($row['state_json'], true);
    $state = normalizeState($state);
    $state['version'] = (int)$row['version'];
    $state['updatedAt'] = $row['updated_at'];
    return $state;
}

function getQuizByDisplayId(array $quizList, int $displayId): ?array {
    foreach ($quizList as $quiz) {
        if ((int)($quiz['id'] ?? 0) === $displayId) {
            return $quiz;
        }
    }
    return null;
}

function saveState(SQLite3 $db, array $state): array {
    ensureRow($db);
    $state = normalizeState($state);

    $current = $db->querySingle('SELECT version FROM panel_state WHERE id = 1', true);
    $nextVersion = ((int)$current['version']) + 1;
    $updatedAt = date('c');

    $state['version'] = $nextVersion;
    $state['updatedAt'] = $updatedAt;

    $stmt = $db->prepare('
        UPDATE panel_state
        SET state_json = :state_json, version = :version, updated_at = :updated_at
        WHERE id = 1
    ');
    $stmt->bindValue(':state_json', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), SQLITE3_TEXT);
    $stmt->bindValue(':version', $nextVersion, SQLITE3_INTEGER);
    $stmt->bindValue(':updated_at', $updatedAt, SQLITE3_TEXT);
    $stmt->execute();

    publishToAbly([
        'version' => $nextVersion,
        'updatedAt' => $updatedAt
    ]);

    return $state;
}


function normalizeState(array $state): array {
    if (!array_key_exists('answerTelop', $state)) {
        $state['answerTelop'] = '';
    }
    if (!array_key_exists('judgeTelop', $state)) {
        $state['judgeTelop'] = '';
    }
    if (!array_key_exists('judgeTelopType', $state)) {
        $state['judgeTelopType'] = '';
    }
    if (!array_key_exists('judgeTelopNonce', $state)) {
        $state['judgeTelopNonce'] = '';
    }
    if (!array_key_exists('scores', $state) || !is_array($state['scores'])) {
        $state['scores'] = [];
    }
    foreach (['team01', 'team02', 'team03', 'team04'] as $teamId) {
        if (!array_key_exists($teamId, $state['scores'])) {
            $state['scores'][$teamId] = 0;
        }
    }

    if (!array_key_exists('buzzer', $state) || !is_array($state['buzzer'])) {
        $state['buzzer'] = [];
    }
    if (!array_key_exists('isLocked', $state['buzzer'])) {
        $state['buzzer']['isLocked'] = false;
    }
    if (!array_key_exists('winnerTeam', $state['buzzer'])) {
        $state['buzzer']['winnerTeam'] = '';
    }
    if (!array_key_exists('lastPressedAt', $state['buzzer'])) {
        $state['buzzer']['lastPressedAt'] = '';
    }
    if (!array_key_exists('teams', $state['buzzer']) || !is_array($state['buzzer']['teams'])) {
        $state['buzzer']['teams'] = [];
    }

    $defaultColors = [
        'team01' => '#F25C54',
        'team02' => '#29C5E3',
        'team03' => '#76C855',
        'team04' => '#F4D05B',
    ];

    foreach ($defaultColors as $teamId => $color) {
        if (!array_key_exists($teamId, $state['buzzer']['teams']) || !is_array($state['buzzer']['teams'][$teamId])) {
            $state['buzzer']['teams'][$teamId] = [];
        }
        if (!array_key_exists('isOnline', $state['buzzer']['teams'][$teamId])) {
            $state['buzzer']['teams'][$teamId]['isOnline'] = false;
        }
        if (!array_key_exists('isOn', $state['buzzer']['teams'][$teamId])) {
            $state['buzzer']['teams'][$teamId]['isOn'] = false;
        }
        if (!array_key_exists('color', $state['buzzer']['teams'][$teamId])) {
            $state['buzzer']['teams'][$teamId]['color'] = $color;
        }
    }

    return $state;
}

function publishToAbly(array $payload): void {
    $url = 'https://rest.ably.io/channels/' . rawurlencode(ABLY_CHANNEL) . '/messages';
    $body = json_encode([
        [
            'name' => 'panel.updated',
            'data' => $payload
        ]
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode(ABLY_API_KEY),
            'Content-Type: application/json'
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT => 10
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        error_log('Ably publish failed: HTTP=' . $httpCode . ' error=' . $curlError . ' response=' . $response);
    }
}


function quizFetchStatus(): array {
    $quizList = fetchQuizList();
    return [
        'count' => count($quizList),
        'first_ids' => array_map(function ($q) { return (int)($q['id'] ?? 0); }, array_slice($quizList, 0, 10)),
        'sample' => array_slice($quizList, 0, 3),
        'url' => QUIZ_API_URL
    ];
}

$action = $_GET['action'] ?? '';

try {
    $db = getDb();

    if ($action === 'get_state') {
        jsonResponse([
            'ok' => true,
            'data' => readState($db)
        ]);
    }

    if ($action === 'quiz_status') {
        jsonResponse([
            'ok' => true,
            'data' => quizFetchStatus()
        ]);
    }

    if ($action === 'save_state') {
        $raw = file_get_contents('php://input');
        $state = json_decode($raw, true);

        if (!is_array($state)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'reset') {
        $saved = saveState($db, defaultState());
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'reload_quizzes') {
        $state = readState($db);
        $quizList = fetchQuizList();
        $state['quizList'] = $quizList;

        foreach ($state['panels'] as &$panel) {
            $quiz = getQuizByDisplayId($quizList, (int)$panel['displayId']);
            if ($quiz) {
                $panel['questionId'] = $quiz['id'];
                $panel['category'] = $quiz['category'] ?? '';
                $panel['question'] = $quiz['question_text'] ?? '';
                $panel['answer'] = $quiz['answer'] ?? '';
                $panel['explanation'] = $quiz['explanation'] ?? '';
            }
        }
        unset($panel);

        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }



    if ($action === 'set_judge_telop') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $state['judgeTelop'] = (string)($payload['text'] ?? '');
        $state['judgeTelopType'] = (string)($payload['type'] ?? '');
        $state['judgeTelopNonce'] = date('c') . '-' . bin2hex(random_bytes(4));
        $saved = saveState($db, $state);
        jsonResponse(['ok' => true, 'data' => $saved]);
    }

    if ($action === 'clear_judge_telop') {
        $state = readState($db);
        $state['judgeTelop'] = '';
        $state['judgeTelopType'] = '';
        $state['judgeTelopNonce'] = date('c') . '-' . bin2hex(random_bytes(4));
        $saved = saveState($db, $state);
        jsonResponse(['ok' => true, 'data' => $saved]);
    }

    if ($action === 'set_answer_telop') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $state['answerTelop'] = (string)($payload['text'] ?? '');
        $saved = saveState($db, $state);
        jsonResponse(['ok' => true, 'data' => $saved]);
    }

    if ($action === 'clear_answer_telop') {
        $state = readState($db);
        $state['answerTelop'] = '';
        $saved = saveState($db, $state);
        jsonResponse(['ok' => true, 'data' => $saved]);
    }

    if ($action === 'set_scores') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload) || !isset($payload['scores']) || !is_array($payload['scores'])) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        foreach (['team01', 'team02', 'team03', 'team04'] as $teamId) {
            if (isset($payload['scores'][$teamId])) {
                $state['scores'][$teamId] = (int)$payload['scores'][$teamId];
            }
        }

        $saved = saveState($db, $state);
        jsonResponse(['ok' => true, 'data' => $saved]);
    }

    if ($action === 'set_telop') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $state['monitorTelop'] = (string)($payload['text'] ?? '');
        $state['monitorTelopType'] = (string)($payload['type'] ?? '');
        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'clear_telop') {
        $state = readState($db);
        $state['monitorTelop'] = '';
        $state['monitorTelopType'] = '';
        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }


    if ($action === 'buzzer_press') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $teamId = (string)($payload['teamId'] ?? '');
        if (!in_array($teamId, ['team01', 'team02', 'team03', 'team04'], true)) {
            jsonResponse(['ok' => false, 'error' => 'invalid teamId'], 400);
        }

        if (!$state['buzzer']['isLocked']) {
            $state['buzzer']['isLocked'] = true;
            $state['buzzer']['winnerTeam'] = $teamId;
            $state['buzzer']['lastPressedAt'] = date('c');
            foreach (['team01', 'team02', 'team03', 'team04'] as $tid) {
                $state['buzzer']['teams'][$tid]['isOn'] = ($tid === $teamId);
            }
        }

        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'buzzer_reset') {
        $state = readState($db);
        $state['buzzer']['isLocked'] = false;
        $state['buzzer']['winnerTeam'] = '';
        $state['buzzer']['lastPressedAt'] = '';
        foreach (['team01', 'team02', 'team03', 'team04'] as $tid) {
            $state['buzzer']['teams'][$tid]['isOn'] = false;
        }
        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'buzzer_lock') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);
        $state['buzzer']['isLocked'] = (bool)($payload['isLocked'] ?? false);
        if (!$state['buzzer']['isLocked']) {
            $state['buzzer']['winnerTeam'] = '';
            $state['buzzer']['lastPressedAt'] = '';
            foreach (['team01', 'team02', 'team03', 'team04'] as $tid) {
                $state['buzzer']['teams'][$tid]['isOn'] = false;
            }
        }
        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

    if ($action === 'buzzer_online') {
        $state = readState($db);
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            jsonResponse(['ok' => false, 'error' => 'invalid JSON'], 400);
        }

        $teamId = (string)($payload['teamId'] ?? '');
        if (!in_array($teamId, ['team01', 'team02', 'team03', 'team04'], true)) {
            jsonResponse(['ok' => false, 'error' => 'invalid teamId'], 400);
        }

        $state['buzzer']['teams'][$teamId]['isOnline'] = (bool)($payload['isOnline'] ?? false);
        $saved = saveState($db, $state);
        jsonResponse([
            'ok' => true,
            'data' => $saved
        ]);
    }

        jsonResponse(['ok' => false, 'error' => 'unknown action'], 400);

} catch (Throwable $e) {
    jsonResponse([
        'ok' => false,
        'error' => $e->getMessage()
    ], 500);
}
?>