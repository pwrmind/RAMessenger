<?php
// ============================================================
// RAM Messenger V2 — Event Sourcing / Command Journal
// Исправлены идентификаторы: все ID – числа, иконки – solid,
// Font Awesome 6.4.0, проверка ошибок shmop
// ============================================================

error_reporting(E_ALL);
ini_set('display_errors', 1);

if (!function_exists('shmop_open') || !function_exists('sem_get')) {
    die('Необходимы расширения shmop и sysvsem');
}

// ---------- Конфигурация ----------
define('SHM_LIST_SIZE', 2048);
define('SHM_CMD_SIZE', 131072);   // 128 КБ на журнал комнаты
define('MAX_COMMANDS', 500);      // максимальное число команд в буфере
define('MAX_TEXT_LEN', 5000);     // максимальная длина текста сообщения

// ---------- Ключи и семафоры ----------
$listKey = ftok(__FILE__, 'L');
$listSemKey = crc32('room_list_sem');
$listSem = sem_get($listSemKey, 1, 0644, 1);
if ($listSem === false) {
    die('Не удалось создать семафор списка комнат');
}

function room_sem_key($roomKey) {
    return crc32('room_sem_' . $roomKey);
}

function acquire_room_lock($roomKey) {
    $semKey = room_sem_key($roomKey);
    $sem = sem_get($semKey, 1, 0644, 1);
    if ($sem === false) {
        throw new RuntimeException('Не удалось получить семафор комнаты');
    }
    if (!sem_acquire($sem)) {
        throw new RuntimeException('Не удалось захватить семафор комнаты');
    }
    return $sem;
}

function release_room_lock($sem) {
    sem_release($sem);
}

function with_room_lock($roomKey, $callback) {
    $sem = acquire_room_lock($roomKey);
    try {
        return $callback();
    } finally {
        release_room_lock($sem);
    }
}

// ---------- Чтение / запись данных комнаты (журнал команд) ----------
function load_room_data($roomKey) {
    $shm = shmop_open($roomKey, 'c', 0644, SHM_CMD_SIZE);
    if (!$shm) {
        return ['last_id' => 0, 'commands' => []];
    }
    $raw = rtrim(shmop_read($shm, 0, SHM_CMD_SIZE), "\0 ");
    unset($shm);
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['last_id']) || !isset($data['commands'])) {
        return ['last_id' => 0, 'commands' => []];
    }
    return $data;
}

function save_room_data($roomKey, $data) {
    if (count($data['commands']) > MAX_COMMANDS) {
        $data['commands'] = array_slice($data['commands'], -MAX_COMMANDS);
    }
    $json = json_encode($data);
    while (strlen($json) >= SHM_CMD_SIZE && !empty($data['commands'])) {
        array_shift($data['commands']);
        $json = json_encode($data);
    }
    if (strlen($json) >= SHM_CMD_SIZE) {
        $data = ['last_id' => 0, 'commands' => []];
        $json = json_encode($data);
    }
    $shm = shmop_open($roomKey, 'c', 0644, SHM_CMD_SIZE);
    if (!$shm) {
        return false;
    }
    $written = shmop_write($shm, str_repeat("\0", SHM_CMD_SIZE), 0);
    if ($written === false) {
        unset($shm);
        return false;
    }
    $written = shmop_write($shm, $json, 0);
    unset($shm);
    return $written !== false;
}

// ---------- Управление списком комнат ----------
function load_room_list() {
    global $listKey, $listSem;
    if (!sem_acquire($listSem)) {
        return ['general', 'dev', 'random'];
    }
    $shm = shmop_open($listKey, 'c', 0644, SHM_LIST_SIZE);
    $raw = '';
    if ($shm) {
        $raw = rtrim(shmop_read($shm, 0, SHM_LIST_SIZE), "\0 ");
        unset($shm);
    }
    $rooms = $raw ? json_decode($raw, true) : [];
    if (!is_array($rooms) || empty($rooms)) {
        $rooms = ['general', 'dev', 'random'];
        $shm = shmop_open($listKey, 'c', 0644, SHM_LIST_SIZE);
        if ($shm) {
            shmop_write($shm, str_pad(json_encode($rooms), SHM_LIST_SIZE, ' '), 0);
            unset($shm);
        }
    }
    sem_release($listSem);
    return $rooms;
}

function add_room_to_list($newRoom) {
    global $listKey, $listSem;
    if (!sem_acquire($listSem)) return;
    $shm = shmop_open($listKey, 'c', 0644, SHM_LIST_SIZE);
    if ($shm) {
        $raw = rtrim(shmop_read($shm, 0, SHM_LIST_SIZE), "\0 ");
        unset($shm);
        $rooms = $raw ? json_decode($raw, true) : [];
        if (!is_array($rooms)) $rooms = ['general', 'dev', 'random'];
    } else {
        $rooms = ['general', 'dev', 'random'];
    }
    if (!in_array($newRoom, $rooms)) {
        $rooms[] = $newRoom;
        $rooms = array_slice($rooms, -20);
        $shm = shmop_open($listKey, 'c', 0644, SHM_LIST_SIZE);
        if ($shm) {
            shmop_write($shm, str_pad(json_encode($rooms), SHM_LIST_SIZE, ' '), 0);
            unset($shm);
        }
    }
    sem_release($listSem);
}

// ---------- Определение текущей комнаты ----------
$room = isset($_GET['room']) ? preg_replace('/[^a-z0-9_-]/i', '', $_GET['room']) : 'general';
if ($room === '') $room = 'general';
$roomKey = abs(crc32($room)) & 0x7FFFFFFF;

// ---------- Обработка создания комнаты ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['new_room'])) {
    $nr = preg_replace('/[^a-z0-9_-]/i', '', $_POST['new_room']);
    if ($nr) {
        add_room_to_list($nr);
    }
    header('Location: ?room=' . urlencode($nr));
    exit;
}

// ---------- API для команд (POST) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['new_room'])) {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['type'])) {
        http_response_code(400);
        echo json_encode(['error' => 'invalid request']);
        exit;
    }

    $type    = $input['type'];
    $payload = $input['payload'] ?? [];
    $user    = isset($input['user']) ? htmlspecialchars(trim($input['user']), ENT_QUOTES, 'UTF-8') : 'Anonymous';

    if (!in_array($type, ['msg', 'reaction', 'read'], true)) {
        http_response_code(400);
        echo json_encode(['error' => 'unknown command type']);
        exit;
    }

    try {
        $result = with_room_lock($roomKey, function() use ($roomKey, $type, $payload, $user) {
            $data = load_room_data($roomKey);
            $newId = $data['last_id'] + 1;

            $command = [
                'id'        => $newId,
                'type'      => $type,
                'user'      => $user,
                'timestamp' => time(),
                'payload'   => $payload
            ];

            if ($type === 'msg') {
                $text = mb_substr(trim($payload['text'] ?? ''), 0, MAX_TEXT_LEN);
                if ($text === '') return ['error' => 'empty message'];
                $command['payload']['text']     = $text;
                $command['payload']['reply_to'] = isset($payload['reply_to']) ? (int)$payload['reply_to'] : null;
            } elseif ($type === 'reaction') {
                if (empty($payload['target_id']) || empty($payload['emoji'])) {
                    return ['error' => 'invalid reaction data'];
                }
                $command['payload']['target_id'] = (int)$payload['target_id'];
            } elseif ($type === 'read') {
                if (empty($payload['ids']) || !is_array($payload['ids'])) {
                    return ['error' => 'invalid read ids'];
                }
                $command['payload']['ids'] = array_map('intval', $payload['ids']);
            }

            $data['last_id'] = $newId;
            $data['commands'][] = $command;

            if (!save_room_data($roomKey, $data)) {
                return ['error' => 'failed to save to shared memory'];
            }
            return ['status' => 'ok', 'command_id' => $newId];
        });
    } catch (RuntimeException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'server lock error: ' . $e->getMessage()]);
        exit;
    }

    if (isset($result['error'])) {
        http_response_code(400);
    }
    echo json_encode($result);
    exit;
}

// ---------- Синхронизация (GET) ----------
if (isset($_GET['get'])) {
    header('Content-Type: application/json');
    $since = isset($_GET['since']) ? (int)$_GET['since'] : 0;

    try {
        $data = with_room_lock($roomKey, function() use ($roomKey) {
            return load_room_data($roomKey);
        });
    } catch (RuntimeException $e) {
        http_response_code(500);
        echo json_encode(['error' => 'lock error']);
        exit;
    }

    $lastId   = $data['last_id'];
    $commands = [];
    foreach ($data['commands'] as $cmd) {
        if ($cmd['id'] > $since) {
            $commands[] = $cmd;
        }
    }

    echo json_encode([
        'last_id'  => $lastId,
        'commands' => $commands
    ]);
    exit;
}

// ---------- HTML / Клиентская часть ----------
$roomList = load_room_list();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>RAM Messenger V2</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --bg: #0b0e11; --side: #15191c; --accent: #00a884; --text: #e9edef; --msg-me: #005c4b; --msg-other: #202c33; }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: system-ui, -apple-system, sans-serif; }
        body { background: var(--bg); color: var(--text); height: 100vh; display: flex; overflow: hidden; }
        aside { width: 300px; background: var(--side); border-right: 1px solid #2f3942; display: flex; flex-direction: column; z-index: 1000; transition: transform 0.3s ease; }
        main { flex: 1; display: flex; flex-direction: column; background: #0b141a; position: relative; }
        @media (max-width: 768px) {
            aside { position: absolute; left: 0; height: 100%; transform: translateX(-100%); }
            aside.active { transform: translateX(0); }
            .overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 999; }
            .overlay.active { display: block; }
        }
        .side-head { padding: 20px; background: #202c33; display: flex; justify-content: space-between; align-items: center; }
        .room-list { flex: 1; overflow-y: auto; }
        .room-item { padding: 15px 20px; display: flex; align-items: center; gap: 15px; text-decoration: none; color: var(--text); border-bottom: 1px solid #222d34; }
        .room-item.active { background: #2a3942; border-left: 4px solid var(--accent); }
        header { height: 60px; padding: 0 15px; background: #202c33; display: flex; align-items: center; gap: 15px; }
        #menu-btn { cursor: pointer; font-size: 1.2rem; color: var(--accent); }
        #nick-btn { cursor: pointer; background: #2a3942; padding: 5px 10px; border-radius: 20px; font-size: 0.8rem; }
        #chat-window { flex: 1; overflow-y: auto; padding: 15px; display: flex; flex-direction: column; gap: 8px; min-height: 0; }
        .msg { max-width: 80%; padding: 8px 12px; border-radius: 8px; position: relative; line-height: 1.4; word-wrap: break-word; }
        .msg.other { background: var(--msg-other); align-self: flex-start; border-top-left-radius: 0; }
        .msg.me { background: var(--msg-me); align-self: flex-end; border-top-right-radius: 0; }
        .msg-name { font-size: 0.7rem; color: var(--accent); margin-bottom: 2px; font-weight: bold; }
        .msg-text { white-space: pre-wrap; word-break: break-word; }
        .reply-preview { background: rgba(0,0,0,0.2); padding: 4px 8px; border-radius: 6px; font-size: 0.75rem; margin-bottom: 4px; border-left: 2px solid var(--accent); }
        .msg-time { font-size: 0.6rem; color: #8696a0; margin-top: 4px; text-align: right; }
        .msg-actions { display: flex; gap: 8px; margin-top: 4px; justify-content: flex-end; font-size: 0.7rem; }
        .msg-actions span { cursor: pointer; padding: 2px 5px; border-radius: 12px; background: rgba(255,255,255,0.1); }
        .reactions { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 6px; }
        .reaction { background: rgba(255,255,255,0.1); border-radius: 12px; padding: 2px 6px; font-size: 0.7rem; cursor: pointer; display: inline-flex; align-items: center; gap: 3px; }
        .status { display: inline-block; margin-left: 6px; font-size: 0.6rem; }
        .footer { padding: 10px; background: #202c33; display: flex; align-items: flex-end; gap: 10px; }
        .input-wrap { flex: 1; background: #2a3942; border-radius: 20px; padding: 8px 15px; }
        textarea { width: 100%; background: none; border: none; color: #fff; outline: none; resize: none; font-size: 1rem; max-height: 120px; font-family: inherit; }
        .reply-indicator { background: #0b141a; border-radius: 12px; padding: 5px 10px; margin-bottom: 5px; font-size: 0.7rem; display: flex; justify-content: space-between; }
        .btn-send { background: var(--accent); color: #fff; border: none; width: 45px; height: 45px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        #modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.8); z-index: 2000; align-items: center; justify-content: center; padding: 20px; }
        .modal-box { background: #232d36; padding: 25px; border-radius: 12px; width: 100%; max-width: 320px; }
        .modal-box input { width: 100%; padding: 12px; background: #323739; border: 1px solid #444; color: #fff; border-radius: 8px; margin: 15px 0; outline: none; }
        .emoji-picker { display: flex; flex-wrap: wrap; gap: 8px; margin: 10px 0; justify-content: center; }
        .emoji-picker span { font-size: 1.5rem; cursor: pointer; padding: 5px; }
    </style>
</head>
<body>
<div class="overlay" id="overlay" onclick="toggleMenu()"></div>
<div id="modal"><div class="modal-box" id="modal-content"></div></div>

<aside id="sidebar">
    <div class="side-head">
        <h2>CHATS</h2>
        <i class="fa-solid fa-plus-circle" onclick="showCreateRoomModal()" style="cursor:pointer; color:var(--accent); font-size:1.3rem"></i>
    </div>
    <div class="room-list">
        <?php foreach ($roomList as $r): ?>
            <a href="?room=<?= urlencode($r) ?>" class="room-item <?= $room === $r ? 'active' : '' ?>">
                <i class="fa-solid fa-hashtag"></i>
                <div><?= htmlspecialchars($r) ?></div>
            </a>
        <?php endforeach; ?>
    </div>
</aside>

<main>
    <header>
        <i class="fa-solid fa-bars" id="menu-btn" onclick="toggleMenu()"></i>
        <div style="flex:1; font-weight:bold;"># <?= htmlspecialchars($room) ?></div>
        <div id="nick-btn"><i class="fa-regular fa-user"></i> <span id="user-badge"></span></div>
    </header>
    <div id="chat-window"></div>
    <div class="footer">
        <div class="input-wrap">
            <div id="reply-indicator" class="reply-indicator" style="display:none">
                <span>Ответ на сообщение</span>
                <i class="fa-regular fa-circle-xmark" onclick="clearReply()"></i>
            </div>
            <textarea id="msg-input" placeholder="Сообщение" rows="1"></textarea>
        </div>
        <button class="btn-send" id="send-btn"><i class="fa-solid fa-arrow-right"></i></button>
    </div>
</main>

<script>
// ==================== Клиент Event Sourcing (исправлены идентификаторы) ====================
const room = <?= json_encode($room, JSON_UNESCAPED_UNICODE) ?>;
let nick = localStorage.getItem('nick') || 'User' + Math.floor(Math.random() * 9999);
localStorage.setItem('nick', nick);
document.getElementById('user-badge').innerText = nick;

let lastCommandId = 0;
let messagesMap = new Map();   // ключи — числа (id команды)
let msgElements = new Map();
let currentReplyTo = null;
let observer = null;
let isFirstSync = true;

const chatWindow = document.getElementById('chat-window');
const msgInput = document.getElementById('msg-input');
const sendBtn = document.getElementById('send-btn');

function escapeHtml(str) {
    if (!str) return '';
    return str.replace(/[&<>]/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;'}[m]));
}

function toggleMenu() {
    document.getElementById('sidebar').classList.toggle('active');
    document.getElementById('overlay').classList.toggle('active');
}

function hideModal() { document.getElementById('modal').style.display = 'none'; }
function showModal(html) {
    document.getElementById('modal-content').innerHTML = html;
    document.getElementById('modal').style.display = 'flex';
}

function showNickModal() {
    showModal(`
        <h3>Изменить ник</h3>
        <input type="text" id="new-nick" placeholder="Новый ник" value="${escapeHtml(nick)}" maxlength="20">
        <button onclick="changeNick()" style="background:var(--accent); border:none; padding:12px; color:#fff; border-radius:8px; width:100%; font-weight:bold">Сохранить</button>
        <div onclick="hideModal()" style="margin-top:15px; color:#8696a0; text-align:center; cursor:pointer">Отмена</div>
    `);
}

function changeNick() {
    const newNick = document.getElementById('new-nick').value.trim();
    if (newNick) {
        nick = newNick;
        localStorage.setItem('nick', nick);
        document.getElementById('user-badge').innerText = nick;
        hideModal();
        lastCommandId = 0;
        messagesMap.clear();
        msgElements.clear();
        chatWindow.innerHTML = '';
        isFirstSync = true;
        sync();
    }
}

function showCreateRoomModal() {
    showModal(`
        <h3>Новая комната</h3>
        <form method="POST" action="">
            <input type="text" name="new_room" placeholder="Название..." required maxlength="15">
            <button type="submit" style="background:var(--accent); border:none; padding:12px; color:#fff; border-radius:8px; width:100%; font-weight:bold">Создать</button>
            <div onclick="hideModal()" style="margin-top:15px; color:#8696a0; text-align:center; cursor:pointer">Отмена</div>
        </form>
    `);
}

// Передаётся число
function replyToMessage(msgId) {
    const msg = messagesMap.get(msgId);
    if (msg && msg.text) {
        currentReplyTo = msgId;
        document.getElementById('reply-indicator').style.display = 'flex';
        document.getElementById('reply-indicator').querySelector('span').innerHTML =
            `Ответ для ${escapeHtml(msg.user)}: ${escapeHtml(msg.text.substring(0, 50))}…`;
        msgInput.focus();
    }
}

function clearReply() {
    currentReplyTo = null;
    document.getElementById('reply-indicator').style.display = 'none';
}

// msgId — число
function showReactionModal(msgId) {
    const emojis = ['👍', '❤️', '😂', '😮', '😢', '🙏', '🔥', '💩'];
    let html = '<h3>Выберите реакцию</h3><div class="emoji-picker">';
    emojis.forEach(e => html += `<span onclick="sendReaction(${msgId},'${e}')">${e}</span>`);
    html += '</div><div onclick="hideModal()" style="text-align:center; cursor:pointer">Отмена</div>';
    showModal(html);
}

async function sendCommand(type, payload) {
    const resp = await fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ type, room: room, user: nick, payload })
    });
    return resp.json();
}

async function sendMessage(text, replyTo) {
    if (!text.trim()) return;
    const result = await sendCommand('msg', { text, reply_to: replyTo });  // replyTo уже число или null
    if (result.status === 'ok') {
        msgInput.value = '';
        msgInput.style.height = 'auto';
        clearReply();
        sync();
    } else {
        alert('Ошибка отправки: ' + (result.error || 'неизвестная ошибка'));
    }
}

// targetId — число, emoji — строка
async function sendReaction(targetId, emoji) {
    hideModal();
    const result = await sendCommand('reaction', { target_id: targetId, emoji });
    if (result.status === 'ok') {
        sync();
    } else {
        console.warn('Reaction failed:', result);
    }
}

async function sendReadReceipts(ids) {
    if (!ids.length) return;
    await sendCommand('read', { ids });
}

async function sync() {
    try {
        let url = `?room=${encodeURIComponent(room)}&get=1&since=${lastCommandId}`;
        const resp = await fetch(url);
        if (resp.status === 304) return;
        if (!resp.ok) throw new Error('Sync error ' + resp.status);
        const data = await resp.json();

        if (data.last_id < lastCommandId) {
            console.warn('Server state reset detected, clearing local state');
            lastCommandId = 0;
            messagesMap.clear();
            msgElements.clear();
            chatWindow.innerHTML = '';
            isFirstSync = true;
            return sync();
        }

        if (data.commands && data.commands.length) {
            for (const cmd of data.commands) {
                applyCommand(cmd);
            }
            lastCommandId = Math.max(lastCommandId, data.last_id);
            observeVisibleMessages();
            if (isFirstSync) {
                chatWindow.scrollTop = chatWindow.scrollHeight;
                isFirstSync = false;
            } else {
                const lastCmd = data.commands[data.commands.length - 1];
                if (lastCmd && lastCmd.type === 'msg' && lastCmd.user !== nick) {
                    chatWindow.scrollTop = chatWindow.scrollHeight;
                }
            }
        }
    } catch (e) {
        console.warn('sync error', e);
    }
}

function applyCommand(cmd) {
    switch (cmd.type) {
        case 'msg':
            if (!messagesMap.has(cmd.id)) {
                const msg = {
                    id: cmd.id,                                     // число
                    user: cmd.user,
                    text: cmd.payload.text || '',
                    time: new Date(cmd.timestamp * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                    timestamp: cmd.timestamp,
                    reply_to: cmd.payload.reply_to ? Number(cmd.payload.reply_to) : null,  // приводим к числу
                    reactionsData: {},
                    readBy: new Set()
                };
                messagesMap.set(cmd.id, msg);
                renderMessage(msg);
            }
            break;

        case 'reaction':
            {
                const targetId = Number(cmd.payload.target_id);   // обязательно число
                const emoji = cmd.payload.emoji;
                const msg = messagesMap.get(targetId);
                if (msg) {
                    if (!msg.reactionsData) msg.reactionsData = {};
                    if (!msg.reactionsData[emoji]) msg.reactionsData[emoji] = new Set();
                    const users = msg.reactionsData[emoji];
                    if (users.has(cmd.user)) {
                        users.delete(cmd.user);
                    } else {
                        users.add(cmd.user);
                    }
                    if (users.size === 0) delete msg.reactionsData[emoji];
                    updateMessageElement(msg);
                }
            }
            break;

        case 'read':
            {
                const ids = (cmd.payload.ids || []).map(Number);   // массив чисел
                for (const mid of ids) {
                    const msg = messagesMap.get(mid);
                    if (msg) {
                        msg.readBy.add(cmd.user);
                        updateMessageElement(msg);
                    }
                }
            }
            break;
    }
}

function renderMessage(msg) {
    const isMe = (msg.user === nick);
    const div = document.createElement('div');
    div.className = `msg ${isMe ? 'me' : 'other'}`;
    div.dataset.id = msg.id;   // сохраняем как строку для DOM, но всё равно будем доставать как число

    if (!isMe) {
        const nameDiv = document.createElement('div');
        nameDiv.className = 'msg-name';
        nameDiv.textContent = msg.user;
        div.appendChild(nameDiv);
    }

    if (msg.reply_to) {
        const parent = messagesMap.get(msg.reply_to);   // число
        const replyDiv = document.createElement('div');
        replyDiv.className = 'reply-preview';
        if (parent && parent.text) {
            replyDiv.innerHTML = `<i class="fas fa-reply"></i> ${escapeHtml(parent.user)}: ${escapeHtml(parent.text.substring(0, 80))}${parent.text.length > 80 ? '…' : ''}`;
        } else {
            replyDiv.innerHTML = '<i class="fas fa-reply"></i> [сообщение удалено]';
        }
        div.appendChild(replyDiv);
    }

    const textDiv = document.createElement('div');
    textDiv.className = 'msg-text';
    textDiv.innerHTML = escapeHtml(msg.text || '').replace(/\n/g, '<br>');
    div.appendChild(textDiv);

    const timeDiv = document.createElement('div');
    timeDiv.className = 'msg-time';
    timeDiv.innerHTML = msg.time;
    if (isMe) {
        const statusSpan = document.createElement('span');
        statusSpan.className = 'status';
        statusSpan.id = `status-${msg.id}`;
        statusSpan.innerHTML = '<i class="fas fa-check"></i>';
        timeDiv.appendChild(statusSpan);
    }
    div.appendChild(timeDiv);

    const reactionsDiv = document.createElement('div');
    reactionsDiv.className = 'reactions';
    reactionsDiv.id = `reactions-${msg.id}`;
    div.appendChild(reactionsDiv);
    updateReactionsDiv(reactionsDiv, msg);

    // ВАЖНО: id в onclick без кавычек, чтобы передавалось число
    const actionsDiv = document.createElement('div');
    actionsDiv.className = 'msg-actions';
    actionsDiv.innerHTML = `
        <span onclick="showReactionModal(${msg.id})"><i class="fa-regular fa-face-smile"></i></span>
        <span onclick="replyToMessage(${msg.id})"><i class="fas fa-reply"></i></span>
    `;
    div.appendChild(actionsDiv);

    chatWindow.appendChild(div);
    msgElements.set(msg.id, div);
}

function updateMessageElement(msg) {
    const el = msgElements.get(msg.id);
    if (!el) return;
    if (msg.user === nick) {
        const statusSpan = document.getElementById(`status-${msg.id}`);
        if (statusSpan) {
            statusSpan.innerHTML = msg.readBy.size > 0 ? '<i class="fas fa-eye"></i>' : '<i class="fas fa-check"></i>';
        }
    }
    const reactionsDiv = document.getElementById(`reactions-${msg.id}`);
    if (reactionsDiv) updateReactionsDiv(reactionsDiv, msg);
}

function updateReactionsDiv(container, msg) {
    container.innerHTML = '';
    if (!msg.reactionsData) return;
    for (const [emoji, users] of Object.entries(msg.reactionsData)) {
        if (users.size === 0) continue;
        const span = document.createElement('span');
        span.className = 'reaction';
        span.innerHTML = `${emoji} ${users.size}`;
        span.onclick = (e) => { e.stopPropagation(); sendReaction(msg.id, emoji); };
        container.appendChild(span);
    }
}

function observeVisibleMessages() {
    if (observer) observer.disconnect();
    observer = new IntersectionObserver((entries) => {
        const visibleIds = entries.filter(e => e.isIntersecting).map(e => Number(e.target.dataset.id)).filter(id => id);
        if (visibleIds.length) {
            const toRead = visibleIds.filter(id => {
                const msg = messagesMap.get(id);
                return msg && msg.user !== nick && !msg.readBy.has(nick);
            });
            if (toRead.length) sendReadReceipts(toRead);
        }
    }, { threshold: 0.5 });
    document.querySelectorAll('.msg').forEach(el => observer.observe(el));
}

msgInput.oninput = function() {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight, 120) + 'px';
};
msgInput.onkeydown = (e) => {
    if (e.key === 'Enter' && !e.shiftKey && window.innerWidth > 768) {
        e.preventDefault();
        sendMessage(msgInput.value, currentReplyTo);   // currentReplyTo уже число
    }
};
sendBtn.onclick = () => sendMessage(msgInput.value, currentReplyTo);

sync();
setInterval(sync, 2000);
</script>
</body>
</html>