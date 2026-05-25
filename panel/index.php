<?php
/**
 * AI HUB SaaS — Панель управления
 * Суперадмин: управление клиентами, виджетами, балансами
 * Клиент: дашборд, категории, база знаний, пополнение, история
 */
session_start();
require_once 'config.php';

// === АУТЕНТИФИКАЦИЯ ===
if (isset($_POST['login_action'])) {
    $inputUser = trim($_POST['user'] ?? '');
    $inputPass = $_POST['pass'] ?? '';
    $authenticated = false;
    $authUser = null;

    // 1. Проверяем в таблице users
    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
    $stmt->execute([$inputUser]);
    $dbUser = $stmt->fetch();

    if ($dbUser && password_verify($inputPass, $dbUser['password_hash'])) {
        $authenticated = true;
        $authUser = $dbUser;
    }
    // 2. Фоллбэк на хардкод для суперадмина (обратная совместимость)
    if (!$authenticated && $inputUser === ADMIN_LOGIN && $inputPass === ADMIN_PASS) {
        $authenticated = true;
        // Обновляем хеш пароля при первом входе через хардкод
        if ($dbUser && $dbUser['is_admin']) {
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                ->execute([password_hash($inputPass, PASSWORD_BCRYPT), $dbUser['id']]);
        }
        $authUser = $dbUser ?: ['id' => 1, 'username' => ADMIN_LOGIN, 'is_admin' => 1, 'balance' => 0];
    }

    if ($authenticated && $authUser) {
        $_SESSION['auth'] = true;
        $_SESSION['user_id'] = (int)$authUser['id'];
        $_SESSION['is_admin'] = (bool)$authUser['is_admin'];
        $_SESSION['username'] = $authUser['username'];
        header("Location: index.php");
        exit;
    } else {
        $error = "Неверный логин или пароль";
    }
}

if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// === ЧАТ-БОТ (ПУБЛИЧНЫЙ ВИДЖЕТ) ===
if (isset($_GET['view']) && $_GET['view'] === 'chat') {
    $cat = preg_replace('/[^a-z0-9_]/', '', strtolower($_GET['cat'] ?? 'default'));
    $stmt = $pdo->prepare("SELECT * FROM ai_category_settings WHERE category = ? LIMIT 1");
    $stmt->execute([$cat]);
    $settings = $stmt->fetch() ?: ['greeting' => 'Привет!', 'company_name' => 'AI', 'widget_title' => 'Чат'];
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, interactive-widget=resizes-content">
        <title><?php echo htmlspecialchars($settings['widget_title'] ?? 'Чат'); ?></title>
        <script src="https://cdn.tailwindcss.com"></script>
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <style>
            html, body { height: 100%; margin: 0; padding: 0; overflow: hidden; background: #0f172a; }
            body { color: white; -webkit-tap-highlight-color: transparent; display: flex; flex-direction: column; }
            ::-webkit-scrollbar { width: 4px; }
            ::-webkit-scrollbar-track { background: transparent; }
            ::-webkit-scrollbar-thumb { background: #334155; border-radius: 2px; }
            .select-text { user-select: text; -webkit-user-select: text; }
            .input-fixed-mobile { position: fixed; bottom: 0; left: 0; right: 0; background: #0f172a; z-index: 50; }
        </style>
    </head>
    <body>
        <div id="customToast" class="fixed top-4 left-1/2 transform -translate-x-1/2 bg-emerald-500 text-white px-6 py-3 rounded-full shadow-2xl transition-all duration-300 opacity-0 pointer-events-none z-[100] flex items-center gap-2 translate-y-[-20px] font-bold text-sm">
            <i class="fas fa-check-circle"></i> <span>Текст скопирован!</span>
        </div>
        <div class="p-4 bg-slate-900 border-b border-white/10 flex justify-between items-center z-20 shadow-md shrink-0">
            <div class="font-bold flex items-center gap-2 truncate">
                <div class="w-8 h-8 rounded-full bg-gradient-to-br from-blue-600 to-cyan-500 flex items-center justify-center shadow-lg">
                    <i class="fas fa-robot text-xs"></i>
                </div>
                <span class="text-sm"><?php echo htmlspecialchars($settings['company_name'] ?? 'AI'); ?></span>
            </div>
            <button onclick="clearChat()" class="w-8 h-8 rounded-full bg-slate-800 text-slate-400 hover:text-red-400 hover:bg-slate-700 active:bg-slate-600 flex items-center justify-center transition mr-20" title="Очистить историю">
                <i class="fas fa-trash-alt text-xs"></i>
            </button>
        </div>
        <div id="messages" class="flex-1 overflow-y-auto p-4 pb-[100px] space-y-4 bg-[#0f172a] z-0 w-full">
            <div class="flex flex-col gap-1 items-start max-w-[90%]">
                <div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 select-text">
                    <span class="bot-text"><?php echo nl2br(htmlspecialchars($settings['greeting'] ?? 'Привет!')); ?></span>
                </div>
            </div>
        </div>
        <div id="inputArea" class="input-fixed-mobile p-3 border-t border-white/10 flex items-end gap-2 safe-area-bottom shadow-[0_-5px_20px_rgba(0,0,0,0.5)]">
            <button onclick="startVoice('q')" id="micBtn" class="w-11 h-11 mb-0.5 rounded-xl bg-slate-800 text-slate-400 hover:text-white transition flex-shrink-0 flex items-center justify-center" style="display: none;">
                <i class="fas fa-microphone"></i>
            </button>
            <div class="flex-1 bg-slate-800 rounded-2xl min-h-[44px] max-h-[120px] relative border border-slate-700/50 focus-within:border-blue-500/50 transition">
                <textarea id="q" rows="1" class="w-full bg-transparent text-white p-3 pr-2 resize-none outline-none text-sm leading-relaxed max-h-[120px] scrollbar-hide" placeholder="Ваш вопрос..." style="height: 44px;"></textarea>
            </div>
            <button onclick="send()" class="w-11 h-11 mb-0.5 rounded-xl bg-gradient-to-br from-blue-600 to-blue-500 text-white shadow-lg shadow-blue-500/20 hover:opacity-90 transition flex-shrink-0 flex items-center justify-center active:scale-95">
                <i class="fas fa-paper-plane text-sm"></i>
            </button>
        </div>
        <script>
            const cat = "<?php echo $cat; ?>";
            const textarea = document.getElementById('q');
            const messages = document.getElementById('messages');
            const micBtn = document.getElementById('micBtn');
            if ('webkitSpeechRecognition' in window && (window.location.protocol === 'https:' || window.location.hostname === 'localhost')) {
                micBtn.style.display = 'flex';
            }
            textarea.addEventListener('input', function() { this.style.height = 'auto'; this.style.height = Math.min(this.scrollHeight, 120) + 'px'; });
            textarea.addEventListener('keydown', function(e) { if(e.key === 'Enter' && !e.shiftKey && window.innerWidth > 768) { e.preventDefault(); send(); } });
            textarea.addEventListener('focus', function() { setTimeout(() => { messages.scrollTop = messages.scrollHeight; document.getElementById('inputArea').scrollIntoView(false); }, 300); });
            function clearChat() {
                if(confirm('Очистить переписку?')) {
                    const greeting = `<?php echo str_replace(["\r", "\n"], "", nl2br(htmlspecialchars($settings['greeting'] ?? 'Привет!'))); ?>`;
                    messages.innerHTML = `<div class="flex flex-col gap-1 items-start max-w-[90%]"><div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 select-text"><span class="bot-text">${greeting}</span></div></div>`;
                }
            }
            function showToast() { const t = document.getElementById('customToast'); t.classList.remove('opacity-0','translate-y-[-20px]'); setTimeout(() => t.classList.add('opacity-0','translate-y-[-20px]'), 2000); }
            function copyText(btn) {
                const tc = btn.parentElement.querySelector('.bot-text'); if (!tc) return;
                let text = tc.innerText.replace(/\*\*/g, '');
                navigator.clipboard.writeText(text).then(() => { showToast(); }).catch(() => {
                    const ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta); showToast();
                });
            }
            async function send() {
                const val = textarea.value.trim(); if(!val) return;
                messages.innerHTML += `<div class="flex flex-col gap-1 items-end ml-auto max-w-[90%]"><div class="bg-blue-600 p-3 px-4 rounded-2xl rounded-tr-none text-sm text-white leading-relaxed shadow-md select-text">${val.replace(/\n/g,'<br>')}</div></div>`;
                textarea.value = ''; textarea.style.height = '44px';
                const loadId = 'l-' + Date.now();
                messages.innerHTML += `<div id="${loadId}" class="flex flex-col gap-1 items-start max-w-[90%]"><div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm text-slate-400 animate-pulse border border-slate-700/50">Думаю...</div></div>`;
                messages.scrollTop = messages.scrollHeight;
                try {
                    const fd = new FormData(); fd.append('action','ask'); fd.append('question',val); fd.append('category',cat);
                    const res = await fetch('api.php', {method:'POST', body:fd}); const data = await res.json();
                    document.getElementById(loadId)?.remove();
                    let ans = data.choices ? data.choices[0].message.content : (data.message || 'Ошибка');
                    ans = ans.replace(/\*\*(.*?)\*\*/g, '<b>$1</b>').replace(/\n/g, '<br>');
                    messages.innerHTML += `<div class="flex flex-col gap-1 items-start max-w-[90%]"><div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 select-text"><span class="bot-text">${ans}</span><div class="flex gap-2 mt-2 pt-2 border-t border-slate-700/30"><button onclick="copyText(this)" class="text-xs text-slate-500 hover:text-blue-400 transition px-2 py-1 rounded-lg hover:bg-slate-700/50"><i class="far fa-copy"></i></button></div></div></div>`;
                    messages.scrollTop = messages.scrollHeight;
                } catch(e) { document.getElementById(loadId)?.remove(); messages.innerHTML += `<div class="text-red-400 text-sm text-center">Ошибка соединения</div>`; }
            }
            function startVoice(inputId) {
                if (!('webkitSpeechRecognition' in window)) return;
                const recognition = new webkitSpeechRecognition(); recognition.lang = 'ru-RU'; recognition.interimResults = true;
                const btn = document.getElementById('micBtn'); const icon = btn.querySelector('i');
                recognition.onerror = function(e) { icon.className = 'fas fa-microphone'; btn.classList.remove('bg-red-600','text-white','animate-pulse'); btn.classList.add('bg-slate-800','text-slate-400'); };
                recognition.onstart = function() { icon.className = 'fas fa-stop'; btn.classList.add('bg-red-600','text-white','animate-pulse'); btn.classList.remove('bg-slate-800','text-slate-400'); };
                recognition.onend = function() { icon.className = 'fas fa-microphone'; btn.classList.remove('bg-red-600','text-white','animate-pulse'); btn.classList.add('bg-slate-800','text-slate-400'); };
                let final_transcript = '';
                recognition.onresult = function(event) {
                    let interim_transcript = '';
                    for (let i = event.resultIndex; i < event.results.length; ++i) {
                        if (event.results[i].isFinal) final_transcript += event.results[i][0].transcript;
                        else interim_transcript += event.results[i][0].transcript;
                    }
                    const txt = document.getElementById(inputId);
                    if (final_transcript || interim_transcript) { txt.value = final_transcript + interim_transcript; txt.style.height = 'auto'; txt.style.height = txt.scrollHeight + 'px'; }
                };
                recognition.start();
            }
        </script>
    </body>
    </html>
    <?php
    exit;
}

// === СТРАНИЦА ЛОГИНА ===
if (!isset($_SESSION['auth']) || !$_SESSION['auth']): ?>
<!DOCTYPE html>
<html lang="ru">
<head><meta charset="UTF-8"><title>AI HUB — Вход</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="bg-slate-950 flex items-center justify-center h-screen text-white">
    <form method="POST" class="bg-slate-900 p-10 rounded-3xl border border-slate-800 w-96 shadow-2xl">
        <h1 class="text-2xl font-bold mb-2 text-center bg-gradient-to-r from-blue-400 to-purple-400 text-transparent bg-clip-text">AI HUB</h1>
        <p class="text-slate-500 text-xs text-center mb-6 tracking-widest">CONTROL PANEL</p>
        <?php if(isset($error)): ?><div class="text-red-500 mb-4 text-center text-sm"><?php echo $error; ?></div><?php endif; ?>
        <input type="hidden" name="login_action" value="1">
        <input name="user" placeholder="Логин" required class="w-full bg-slate-800 p-4 rounded-xl mb-4 text-white border border-slate-700 focus:border-blue-500 outline-none transition">
        <input type="password" name="pass" placeholder="Пароль" required class="w-full bg-slate-800 p-4 rounded-xl mb-6 text-white border border-slate-700 focus:border-blue-500 outline-none transition">
        <button class="w-full bg-blue-600 py-4 rounded-xl font-bold hover:bg-blue-500 transition shadow-lg shadow-blue-500/20">ВОЙТИ</button>
    </form>
</body>
</html>
<?php exit; endif;

// === ОПРЕДЕЛЯЕМ РОЛЬ ===
$isAdmin = !empty($_SESSION['is_admin']);
$currentUserId = (int)$_SESSION['user_id'];
$currentUsername = $_SESSION['username'] ?? 'user';
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>AI HUB — <?php echo $isAdmin ? 'Суперадмин' : htmlspecialchars($currentUsername); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        body { background: #0f172a; color: white; }
        .glass { background: rgba(30,41,59,0.7); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.05); }
        .modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.8); z-index: 50; align-items: center; justify-content: center; }
        .modal.active { display: flex; }
        .custom-scroll::-webkit-scrollbar { width: 6px; }
        .custom-scroll::-webkit-scrollbar-thumb { background: #475569; border-radius: 10px; }
        .tab-btn { transition: all 0.2s; }
        .tab-btn.active { background: #2563eb; color: white; }
        .tab-content { display: none; }
        .tab-content.active { display: block; }
    </style>
</head>
<body class="p-4 md:p-6">
<div class="max-w-7xl mx-auto">
    <!-- ШАПКА -->
    <header class="flex flex-col md:flex-row justify-between items-start md:items-center mb-8 gap-4">
        <div>
            <h1 class="text-3xl md:text-4xl font-black bg-gradient-to-r from-blue-400 to-purple-400 text-transparent bg-clip-text">AI HUB</h1>
            <p class="text-slate-500 text-xs tracking-[0.3em] font-bold mt-1">
                <?php echo $isAdmin ? 'SUPER ADMIN' : htmlspecialchars(mb_strtoupper($currentUsername)); ?>
            </p>
        </div>
        <div class="flex items-center gap-3">
            <?php if (!$isAdmin): ?>
            <div class="bg-slate-800 px-4 py-2 rounded-xl text-sm">
                <span class="text-slate-400">Баланс:</span>
                <span id="headerBalance" class="font-bold text-emerald-400 ml-1">...</span>
                <span class="text-slate-500 text-xs">RUB</span>
            </div>
            <?php endif; ?>
            <span class="text-slate-400 text-sm"><i class="fas fa-user mr-1"></i><?php echo htmlspecialchars($currentUsername); ?></span>
            <a href="?logout=1" class="bg-slate-800 px-3 py-2 rounded-lg hover:bg-red-900/50 transition text-sm"><i class="fas fa-power-off"></i></a>
        </div>
    </header>

    <!-- ТАБЫ НАВИГАЦИИ -->
    <div class="flex flex-wrap gap-2 mb-8">
        <?php if ($isAdmin): ?>
        <button onclick="switchTab('clients')" class="tab-btn active px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-users mr-2"></i>Клиенты</button>
        <button onclick="switchTab('categories')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-th-large mr-2"></i>Все категории</button>
        <button onclick="switchTab('upload')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-cloud-upload-alt mr-2"></i>Загрузка</button>
        <button onclick="switchTab('judge')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-gavel mr-2"></i>Модерация</button>
        <button onclick="switchTab('testchat')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-vial mr-2"></i>Тест-чат</button>
        <?php else: ?>
        <button onclick="switchTab('dashboard')" class="tab-btn active px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-chart-line mr-2"></i>Дашборд</button>
        <button onclick="switchTab('categories')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-th-large mr-2"></i>Мои категории</button>
        <button onclick="switchTab('upload')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-cloud-upload-alt mr-2"></i>Загрузка</button>
        <button onclick="switchTab('topup')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-wallet mr-2"></i>Пополнить</button>
        <button onclick="switchTab('history')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-history mr-2"></i>История</button>
        <button onclick="switchTab('judge')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-gavel mr-2"></i>Модерация</button>
        <button onclick="switchTab('testchat')" class="tab-btn px-5 py-2.5 rounded-xl bg-slate-800 text-sm font-bold"><i class="fas fa-vial mr-2"></i>Тест-чат</button>
        <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
    <!-- ============================================================ -->
    <!-- СУПЕРАДМИН: КЛИЕНТЫ -->
    <!-- ============================================================ -->
    <div id="tab-clients" class="tab-content active">
        <div class="flex justify-between items-center mb-6">
            <h2 class="text-2xl font-bold flex items-center gap-2"><i class="fas fa-users text-blue-400"></i> Управление клиентами</h2>
            <button onclick="createClient()" class="bg-blue-600 hover:bg-blue-500 px-5 py-2.5 rounded-xl font-bold text-sm transition shadow-lg shadow-blue-500/20">
                <i class="fas fa-plus mr-2"></i>Новый клиент
            </button>
        </div>
        <div id="clientsList" class="space-y-3">
            <div class="text-center text-slate-500 py-10"><i class="fas fa-circle-notch fa-spin mr-2"></i>Загрузка...</div>
        </div>
    </div>
    <?php else: ?>
    <!-- ============================================================ -->
    <!-- КЛИЕНТ: ДАШБОРД -->
    <!-- ============================================================ -->
    <div id="tab-dashboard" class="tab-content active">
        <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-chart-line text-blue-400"></i> Дашборд</h2>
        <div id="dashboardContent" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            <div class="text-center text-slate-500 py-10 col-span-4"><i class="fas fa-circle-notch fa-spin mr-2"></i>Загрузка...</div>
        </div>
        <div class="glass p-6 rounded-3xl">
            <h3 class="text-lg font-bold mb-4"><i class="fas fa-list-alt text-purple-400 mr-2"></i>Последние операции</h3>
            <div id="recentOps" class="space-y-2">
                <div class="text-center text-slate-500 py-4">Загрузка...</div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- ОБЩЕЕ: КАТЕГОРИИ -->
    <!-- ============================================================ -->
    <div id="tab-categories" class="tab-content">
        <div class="flex justify-between items-center mb-6">
            <h2 class="text-2xl font-bold flex items-center gap-2">
                <i class="fas fa-th-large text-purple-400"></i>
                <?php echo $isAdmin ? 'Все категории' : 'Мои категории'; ?>
            </h2>
            <button onclick="createCategory()" class="bg-purple-600 hover:bg-purple-500 px-5 py-2.5 rounded-xl font-bold text-sm transition">
                <i class="fas fa-plus mr-2"></i>Новая категория
            </button>
        </div>
        <div id="categoriesList" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
            <div class="text-center text-slate-500 py-10 col-span-3"><i class="fas fa-circle-notch fa-spin mr-2"></i>Загрузка...</div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ОБЩЕЕ: ЗАГРУЗКА ЗНАНИЙ -->
    <!-- ============================================================ -->
    <div id="tab-upload" class="tab-content">
        <div class="glass p-8 rounded-3xl">
            <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-cloud-upload-alt text-blue-400"></i> Загрузка знаний</h2>
            <form id="importForm" class="space-y-4">
                <div class="flex flex-col md:flex-row gap-4">
                    <?php if ($isAdmin): ?>
                    <select id="uploadClient" onchange="loadClientCategories(this.value)" class="md:w-1/3 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white">
                        <option value="">Выберите клиента...</option>
                    </select>
                    <?php endif; ?>
                    <select name="category" id="uploadCategory" required class="flex-1 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white">
                        <option value="">Выберите категорию...</option>
                    </select>
                </div>
                <div class="flex flex-col md:flex-row gap-4 items-start">
                    <input type="file" name="files[]" multiple class="flex-1 text-sm text-slate-400 file:mr-4 file:py-4 file:px-6 file:rounded-xl file:border-0 file:text-sm file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer bg-slate-900 rounded-xl border border-slate-700 w-full">
                    <button type="submit" class="bg-gradient-to-r from-green-500 to-emerald-600 px-8 py-4 rounded-xl font-bold hover:shadow-lg hover:shadow-green-500/20 transition whitespace-nowrap">ЗАГРУЗИТЬ</button>
                </div>
            </form>
        </div>
    </div>

    <?php if (!$isAdmin): ?>
    <!-- ============================================================ -->
    <!-- КЛИЕНТ: ПОПОЛНЕНИЕ БАЛАНСА -->
    <!-- ============================================================ -->
    <div id="tab-topup" class="tab-content">
        <div class="glass p-8 rounded-3xl max-w-2xl">
            <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-wallet text-emerald-400"></i> Пополнение баланса</h2>
            <p class="text-slate-400 mb-6">Выберите сумму пополнения или введите произвольную:</p>
            <div class="grid grid-cols-3 gap-4 mb-6">
                <button onclick="setTopupAmount(500)" class="bg-slate-800 hover:bg-blue-600 p-4 rounded-xl text-center transition border border-slate-700 hover:border-blue-500">
                    <div class="text-2xl font-bold">500</div>
                    <div class="text-xs text-slate-400 mt-1">~1M токенов</div>
                </button>
                <button onclick="setTopupAmount(3000)" class="bg-slate-800 hover:bg-blue-600 p-4 rounded-xl text-center transition border border-slate-700 hover:border-blue-500">
                    <div class="text-2xl font-bold">3 000</div>
                    <div class="text-xs text-slate-400 mt-1">~7M токенов</div>
                </button>
                <button onclick="setTopupAmount(9000)" class="bg-slate-800 hover:bg-blue-600 p-4 rounded-xl text-center transition border border-slate-700 hover:border-blue-500">
                    <div class="text-2xl font-bold">9 000</div>
                    <div class="text-xs text-slate-400 mt-1">~30M токенов</div>
                </button>
            </div>
            <div class="flex gap-4">
                <input type="number" id="topupAmount" placeholder="Сумма в рублях (мин. 100)" min="100" step="1" class="flex-1 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white focus:border-blue-500 outline-none transition">
                <button onclick="doTopup()" class="bg-gradient-to-r from-emerald-500 to-green-600 px-8 py-4 rounded-xl font-bold hover:shadow-lg transition">ОПЛАТИТЬ</button>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- КЛИЕНТ: ИСТОРИЯ -->
    <!-- ============================================================ -->
    <div id="tab-history" class="tab-content">
        <div class="flex flex-wrap gap-2 mb-6">
            <button onclick="showHistory('tokens')" id="histTokensBtn" class="bg-blue-600 px-4 py-2 rounded-xl text-sm font-bold transition">Списания токенов</button>
            <button onclick="showHistory('payments')" id="histPaymentsBtn" class="bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold transition">Платежи</button>
        </div>
        <div id="historyContent" class="glass rounded-3xl overflow-hidden">
            <div class="text-center text-slate-500 py-10">Загрузка...</div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ============================================================ -->
    <!-- МОДЕРАЦИЯ / JUDGE -->
    <!-- ============================================================ -->
    <div id="tab-judge" class="tab-content">
        <div class="glass p-6 rounded-3xl mb-6">
            <div class="flex justify-between items-center mb-6">
                <h2 class="text-2xl font-bold flex items-center gap-2"><i class="fas fa-gavel text-amber-400"></i> Модерация памяти</h2>
                <div class="flex gap-2">
                    <button onclick="judgeLoadEntries('pending')" id="judgeFilterPending" class="bg-amber-600 px-4 py-2 rounded-xl text-sm font-bold transition">Ожидающие</button>
                    <button onclick="judgeLoadEntries('approved')" id="judgeFilterApproved" class="bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold transition">Одобренные</button>
                    <button onclick="judgeLoadEntries('rejected')" id="judgeFilterRejected" class="bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold transition">Отклоненные</button>
                    <button onclick="judgeLoadEntries('')" id="judgeFilterAll" class="bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold transition">Все</button>
                </div>
            </div>

            <!-- Stats bar -->
            <div id="judgeStats" class="grid grid-cols-4 gap-4 mb-6">
                <div class="bg-slate-800/50 p-4 rounded-2xl text-center">
                    <div class="text-2xl font-bold text-amber-400" id="statPending">-</div>
                    <div class="text-xs text-slate-400 mt-1">Ожидающие</div>
                </div>
                <div class="bg-slate-800/50 p-4 rounded-2xl text-center">
                    <div class="text-2xl font-bold text-emerald-400" id="statApproved">-</div>
                    <div class="text-xs text-slate-400 mt-1">Одобренные</div>
                </div>
                <div class="bg-slate-800/50 p-4 rounded-2xl text-center">
                    <div class="text-2xl font-bold text-red-400" id="statRejected">-</div>
                    <div class="text-xs text-slate-400 mt-1">Отклоненные</div>
                </div>
                <div class="bg-slate-800/50 p-4 rounded-2xl text-center">
                    <div class="text-2xl font-bold text-blue-400" id="statTotal">-</div>
                    <div class="text-xs text-slate-400 mt-1">Всего</div>
                </div>
            </div>

            <!-- Bulk actions -->
            <div id="judgeBulk" class="hidden flex gap-2 mb-4">
                <button onclick="judgeBulkApprove()" class="bg-emerald-600 hover:bg-emerald-500 px-4 py-2 rounded-xl text-sm font-bold transition">
                    <i class="fas fa-check-double mr-1"></i>Одобрить выбранные
                </button>
                <button onclick="judgeBulkReject()" class="bg-red-600 hover:bg-red-500 px-4 py-2 rounded-xl text-sm font-bold transition">
                    <i class="fas fa-times mr-1"></i>Отклонить выбранные
                </button>
                <span id="judgeSelectedCount" class="text-slate-400 text-sm self-center ml-2"></span>
            </div>

            <!-- Entries list -->
            <div id="judgeEntries" class="space-y-4">
                <div class="text-center text-slate-500 py-10"><i class="fas fa-circle-notch fa-spin mr-2"></i>Загрузка...</div>
            </div>

            <!-- Pagination -->
            <div id="judgePagination" class="flex justify-center gap-2 mt-6"></div>
        </div>

        <!-- Entry detail modal -->
        <div id="judgeModal" class="hidden fixed inset-0 z-50 flex items-center justify-center bg-black/70">
            <div class="bg-slate-900 rounded-3xl max-w-3xl w-full mx-4 max-h-[90vh] overflow-y-auto p-8 border border-slate-700/50">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-xl font-bold"><i class="fas fa-eye text-blue-400 mr-2"></i>Просмотр записи</h3>
                    <button onclick="judgeCloseModal()" class="text-slate-400 hover:text-white text-xl"><i class="fas fa-times"></i></button>
                </div>
                <div id="judgeModalContent"></div>
            </div>
        </div>
    </div>

    <!-- ============================================================ -->
    <!-- ОБЩЕЕ: ТЕСТ-ЧАТ -->
    <!-- ============================================================ -->
    <div id="tab-testchat" class="tab-content">
        <div class="glass p-8 rounded-3xl">
            <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-vial text-pink-400"></i> Тестовый чат</h2>
            <div class="flex gap-3 mb-4">
                <select id="chatCategory" class="w-1/3 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white">
                    <option value="">Категория...</option>
                </select>
                <input id="chatQuestion" placeholder="Вопрос для теста..." class="flex-1 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white" onkeydown="if(event.key==='Enter')testConsole()">
                <button onclick="testConsole()" class="bg-gradient-to-r from-purple-600 to-pink-500 w-16 rounded-xl hover:opacity-90 flex items-center justify-center shadow-lg">
                    <i class="fas fa-paper-plane"></i>
                </button>
            </div>
            <div id="chatOutput" class="h-64 overflow-y-auto bg-slate-950/50 rounded-2xl p-4 border border-slate-800 custom-scroll space-y-3"></div>
        </div>
    </div>
</div>

<!-- ============================================================ -->
<!-- МОДАЛЬНЫЕ ОКНА -->
<!-- ============================================================ -->

<!-- Модалка настроек категории -->
<div id="modalSettings" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-2xl border border-slate-700 shadow-2xl relative">
        <button onclick="closeModal('modalSettings')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6">Настройки AI</h2>
        <input type="hidden" id="setCurrentCat">
        <input type="hidden" id="setCurrentUserId">
        <div class="space-y-4">
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold ml-1">Название компании</label>
                <input id="setCompany" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none transition">
            </div>
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold ml-1">Заголовок виджета</label>
                <input id="setTitle" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none transition">
            </div>
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold ml-1">Приветствие в чате</label>
                <textarea id="setGreeting" rows="2" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none transition"></textarea>
            </div>
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold ml-1">Системный промпт</label>
                <textarea id="setPrompt" rows="6" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none transition font-mono text-sm"></textarea>
            </div>
            <div class="bg-slate-800 border border-slate-700 p-4 rounded-xl flex items-center gap-3 hover:border-blue-500 transition">
                <input type="checkbox" id="setLearning" class="w-5 h-5 accent-blue-600 rounded cursor-pointer">
                <div>
                    <label for="setLearning" class="font-bold text-white cursor-pointer select-none">Включить автообучение</label>
                    <div class="text-xs text-slate-400 mt-1">AI будет запоминать свои удачные ответы.</div>
                </div>
            </div>
            <button onclick="saveSettings()" class="w-full bg-blue-600 py-4 rounded-xl font-bold hover:bg-blue-500 transition mt-4">СОХРАНИТЬ</button>
        </div>
    </div>
</div>

<!-- Модалка виджет-кода -->
<div id="modalWidget" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] overflow-y-auto">
        <button onclick="closeModal('modalWidget')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6 text-green-400"><i class="fas fa-code mr-2"></i>Интеграция виджета</h2>
        <div class="mb-8">
            <h3 class="text-white font-bold mb-2"><i class="fas fa-link text-blue-500 mr-2"></i>Прямая ссылка</h3>
            <div class="bg-black p-4 rounded-xl font-mono text-sm text-slate-300 break-all select-all border border-slate-800" id="widgetLink"></div>
            <a id="testLink" href="#" target="_blank" class="mt-2 text-blue-400 hover:text-blue-300 text-sm font-bold inline-block">Открыть <i class="fas fa-external-link-alt ml-1"></i></a>
        </div>
        <div class="mb-8">
            <h3 class="text-white font-bold mb-2"><i class="fas fa-window-maximize text-purple-500 mr-2"></i>iFrame</h3>
            <textarea id="codeFrame" readonly class="w-full h-20 bg-black p-4 rounded-xl font-mono text-sm text-purple-300 border border-slate-800 focus:outline-none"></textarea>
        </div>
        <div>
            <h3 class="text-white font-bold mb-2"><i class="fas fa-robot text-yellow-500 mr-2"></i>JS Виджет (Кнопка)</h3>
            <p class="text-xs text-slate-500 mb-2">На телефоне — полный экран, на ПК — всплывающее окно.</p>
            <textarea id="codeWidget" readonly class="w-full h-48 bg-black p-4 rounded-xl font-mono text-sm text-yellow-300 border border-slate-800 focus:outline-none"></textarea>
        </div>
    </div>
</div>

<!-- Модалка файлов -->
<div id="modalFiles" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] overflow-y-auto">
        <button onclick="closeModal('modalFiles')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6 text-purple-400"><i class="fas fa-folder-open mr-2"></i>Файлы базы знаний</h2>
        <div id="filesListContent" class="space-y-3"></div>
    </div>
</div>

<!-- Модалка чанков -->
<div id="modalChunks" class="modal" style="z-index: 60;">
    <div class="bg-slate-950 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] flex flex-col">
        <button onclick="closeModal('modalChunks')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-xl font-bold mb-2 text-blue-400"><i class="fas fa-align-left mr-2"></i>Просмотр текста</h2>
        <h3 id="chunkFileName" class="text-sm text-slate-500 mb-4 font-mono"></h3>
        <div id="chunksListContent" class="space-y-4 overflow-y-auto pr-2 custom-scroll flex-1"></div>
    </div>
</div>

<?php if ($isAdmin): ?>
<!-- Модалка: детали клиента -->
<div id="modalClientDetail" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-3xl border border-slate-700 shadow-2xl relative max-h-[90vh] overflow-y-auto">
        <button onclick="closeModal('modalClientDetail')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6" id="clientDetailTitle">Клиент</h2>
        <input type="hidden" id="clientDetailId">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-6">
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold">Логин</label>
                <input id="clientDetailUsername" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none">
            </div>
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold">Новый пароль (пусто = не менять)</label>
                <input type="text" id="clientDetailPassword" class="w-full bg-slate-800 border border-slate-700 p-3 rounded-xl mt-1 focus:border-blue-500 outline-none" placeholder="Оставьте пустым">
            </div>
        </div>
        <div class="flex gap-3 mb-6">
            <button onclick="saveClientDetails()" class="bg-blue-600 hover:bg-blue-500 px-6 py-3 rounded-xl font-bold text-sm transition">Сохранить</button>
        </div>
        <hr class="border-slate-700 mb-6">
        <h3 class="font-bold mb-4"><i class="fas fa-wallet text-emerald-400 mr-2"></i>Баланс</h3>
        <div class="flex gap-3 mb-6 items-end">
            <div>
                <label class="text-xs text-slate-500 uppercase font-bold">Текущий</label>
                <div id="clientDetailBalance" class="text-2xl font-bold text-emerald-400 mt-1">0.00</div>
            </div>
            <input type="number" id="clientTopupAmount" placeholder="Сумма" min="1" class="bg-slate-800 border border-slate-700 p-3 rounded-xl focus:border-emerald-500 outline-none w-40">
            <button onclick="adminTopupClient()" class="bg-emerald-600 hover:bg-emerald-500 px-5 py-3 rounded-xl font-bold text-sm transition">Пополнить</button>
        </div>
        <hr class="border-slate-700 mb-6">
        <h3 class="font-bold mb-4"><i class="fas fa-th-large text-purple-400 mr-2"></i>Категории клиента</h3>
        <div id="clientDetailCategories" class="space-y-2"></div>
    </div>
</div>
<?php endif; ?>

<!-- ============================================================ -->
<!-- JAVASCRIPT -->
<!-- ============================================================ -->
<script>
const IS_ADMIN = <?php echo $isAdmin ? 'true' : 'false'; ?>;
const MY_USER_ID = <?php echo $currentUserId; ?>;

// === НАВИГАЦИЯ ===
function switchTab(name) {
    document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
    const tab = document.getElementById('tab-' + name);
    if (tab) tab.classList.add('active');
    event.currentTarget.classList.add('active');

    if (name === 'clients') loadClients();
    if (name === 'categories') loadCategories();
    if (name === 'dashboard') loadDashboard();
    if (name === 'history') showHistory('tokens');
    if (name === 'upload') loadUploadSelectors();
    if (name === 'testchat') loadTestChatCategories();
    if (name === 'judge') judgeLoadEntries('pending');
}

function closeModal(id) { document.getElementById(id).classList.remove('active'); }

async function apiCall(action, extra = {}) {
    const fd = new FormData();
    fd.append('action', action);
    for (const [k, v] of Object.entries(extra)) fd.append(k, v);
    const res = await fetch('api.php', { method: 'POST', body: fd });
    return res.json();
}

// === СУПЕРАДМИН: КЛИЕНТЫ ===
async function loadClients() {
    if (!IS_ADMIN) return;
    const data = await apiCall('list_clients');
    const el = document.getElementById('clientsList');
    if (!data.length) { el.innerHTML = '<div class="text-center text-slate-500 py-10">Нет клиентов. Нажмите «Новый клиент».</div>'; return; }
    let html = `<div class="glass rounded-2xl overflow-hidden"><table class="w-full text-sm"><thead><tr class="text-slate-400 text-xs uppercase tracking-wider border-b border-slate-700">
        <th class="p-4 text-left">Логин</th><th class="p-4 text-right">Баланс (RUB)</th><th class="p-4 text-right">Категорий</th><th class="p-4 text-right">Потрачено</th><th class="p-4 text-right">Дата</th><th class="p-4 text-center">Действия</th>
    </tr></thead><tbody>`;
    data.forEach(c => {
        html += `<tr class="border-b border-slate-800 hover:bg-slate-800/50 transition">
            <td class="p-4 font-bold">${esc(c.username)}</td>
            <td class="p-4 text-right font-mono ${parseFloat(c.balance) > 0 ? 'text-emerald-400' : 'text-red-400'}">${parseFloat(c.balance).toFixed(2)}</td>
            <td class="p-4 text-right">${c.categories_count}</td>
            <td class="p-4 text-right font-mono text-slate-400">${parseFloat(c.total_spent).toFixed(2)}</td>
            <td class="p-4 text-right text-slate-500 text-xs">${c.created_at}</td>
            <td class="p-4 text-center">
                <button onclick="openClientDetail(${c.id}, '${esc(c.username)}', ${c.balance})" class="bg-blue-600 hover:bg-blue-500 px-3 py-1.5 rounded-lg text-xs font-bold mr-1"><i class="fas fa-edit"></i></button>
                <button onclick="deleteClient(${c.id}, '${esc(c.username)}')" class="bg-red-900/50 hover:bg-red-600 px-3 py-1.5 rounded-lg text-xs font-bold"><i class="fas fa-trash"></i></button>
            </td>
        </tr>`;
    });
    html += '</tbody></table></div>';
    el.innerHTML = html;
}

async function createClient() {
    const { value: formValues } = await Swal.fire({
        title: 'Новый клиент', html:
            '<input id="swal-user" class="swal2-input" placeholder="Логин">' +
            '<input id="swal-pass" class="swal2-input" placeholder="Пароль">',
        showCancelButton: true, cancelButtonText: 'Отмена', confirmButtonText: 'Создать',
        preConfirm: () => ({ username: document.getElementById('swal-user').value, password: document.getElementById('swal-pass').value })
    });
    if (!formValues) return;
    const res = await apiCall('create_client', formValues);
    if (res.status === 'success') { Swal.fire('Готово', res.message, 'success'); loadClients(); }
    else Swal.fire('Ошибка', res.message, 'error');
}

async function openClientDetail(id, username, balance) {
    document.getElementById('clientDetailId').value = id;
    document.getElementById('clientDetailTitle').textContent = 'Клиент: ' + username;
    document.getElementById('clientDetailUsername').value = username;
    document.getElementById('clientDetailPassword').value = '';
    document.getElementById('clientDetailBalance').textContent = parseFloat(balance).toFixed(2) + ' RUB';
    document.getElementById('clientTopupAmount').value = '';

    // Загружаем категории клиента
    const cats = await apiCall('list_categories', { client_id: id });
    const container = document.getElementById('clientDetailCategories');
    if (!cats.length) {
        container.innerHTML = '<div class="text-slate-500 text-sm">Нет категорий</div>';
    } else {
        let html = '';
        cats.forEach(c => {
            html += `<div class="bg-slate-800 p-3 rounded-xl flex justify-between items-center">
                <div><span class="font-bold">${esc(c.company_name || c.category)}</span> <span class="text-xs text-slate-500 font-mono ml-2">${c.category}</span></div>
                <div class="text-xs text-slate-400">${c.files_count} чанков</div>
            </div>`;
        });
        container.innerHTML = html;
    }
    document.getElementById('modalClientDetail').classList.add('active');
}

async function saveClientDetails() {
    const id = document.getElementById('clientDetailId').value;
    const data = { client_id: id, new_username: document.getElementById('clientDetailUsername').value };
    const pass = document.getElementById('clientDetailPassword').value;
    if (pass) data.new_password = pass;
    const res = await apiCall('update_client', data);
    if (res.status === 'success') { Swal.fire('Готово', res.message, 'success'); closeModal('modalClientDetail'); loadClients(); }
    else Swal.fire('Ошибка', res.message, 'error');
}

async function adminTopupClient() {
    const id = document.getElementById('clientDetailId').value;
    const amount = document.getElementById('clientTopupAmount').value;
    if (!amount || amount <= 0) { Swal.fire('Ошибка', 'Введите сумму', 'warning'); return; }
    const res = await apiCall('admin_topup', { client_id: id, amount: amount });
    if (res.status === 'success') {
        document.getElementById('clientDetailBalance').textContent = parseFloat(res.new_balance).toFixed(2) + ' RUB';
        document.getElementById('clientTopupAmount').value = '';
        Swal.fire('Готово', res.message, 'success');
        loadClients();
    } else Swal.fire('Ошибка', res.message, 'error');
}

async function deleteClient(id, username) {
    const result = await Swal.fire({ title: 'Удалить клиента?', text: `${username} — все данные будут удалены!`, icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Удалить', cancelButtonText: 'Отмена' });
    if (result.isConfirmed) {
        const res = await apiCall('delete_client', { client_id: id });
        if (res.status === 'success') { Swal.fire('Удалено', res.message, 'success'); loadClients(); }
        else Swal.fire('Ошибка', res.message, 'error');
    }
}

// === КАТЕГОРИИ ===
async function loadCategories() {
    const extra = IS_ADMIN ? {} : { client_id: MY_USER_ID };
    const data = await apiCall('list_categories', extra);
    const el = document.getElementById('categoriesList');
    if (!data.length) {
        el.innerHTML = '<div class="text-center text-slate-500 py-10 col-span-3">Нет категорий. Нажмите «Новая категория».</div>';
        return;
    }
    let html = '';
    data.forEach(c => {
        const userId = c.user_id;
        const ownerLabel = IS_ADMIN && c.owner_name ? `<span class="text-xs text-blue-400"><i class="fas fa-user mr-1"></i>${esc(c.owner_name)}</span>` : '';
        html += `<div class="glass p-6 rounded-3xl hover:bg-slate-800 transition relative group">
            <h3 class="font-bold text-xl mb-1">${esc(c.company_name || c.category)}</h3>
            <div class="text-xs text-slate-500 font-mono mb-1">ID: ${c.category}</div>
            ${ownerLabel}
            <div class="flex items-center gap-4 text-sm text-slate-400 my-4">
                <div><i class="fas fa-file-alt text-blue-400"></i> ${c.files_count} чанков</div>
            </div>
            <div class="flex gap-2">
                <button onclick="openSettings('${c.category}', ${userId})" class="flex-1 bg-slate-700 py-2 rounded-xl hover:bg-blue-600 transition text-sm font-bold">Настройки</button>
                <button onclick="openFiles('${c.category}', ${userId})" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-purple-600 transition text-sm" title="Файлы"><i class="fas fa-folder-open"></i></button>
                <button onclick="openWidget('${c.category}')" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-green-600 transition text-sm" title="Код виджета"><i class="fas fa-code"></i></button>
                <button onclick="deleteCategory('${c.category}', ${userId})" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-red-600 transition text-sm" title="Удалить"><i class="fas fa-trash"></i></button>
            </div>
        </div>`;
    });
    el.innerHTML = html;
}

async function createCategory() {
    let userId = MY_USER_ID;
    if (IS_ADMIN) {
        const clients = await apiCall('list_clients');
        let options = { [MY_USER_ID]: 'Суперадмин (я)' };
        clients.forEach(c => options[c.id] = c.username);
        const { value: selectedUserId } = await Swal.fire({ title: 'Для какого клиента?', input: 'select', inputOptions: options, showCancelButton: true, cancelButtonText: 'Отмена' });
        if (!selectedUserId) return;
        userId = selectedUserId;
    }
    const { value: name } = await Swal.fire({ title: 'Название категории', input: 'text', inputPlaceholder: 'Например: Greenway', showCancelButton: true, cancelButtonText: 'Отмена' });
    if (!name) return;
    const catId = name.toLowerCase().replace(/[^a-z0-9а-яё]/gi, '').replace(/[а-яё]/gi, '');
    const id = catId || 'cat_' + Date.now();
    await apiCall('save_settings', { category: id, company_name: name, system_prompt: 'Ты эксперт компании ' + name + '.', user_id: userId });
    loadCategories();
    Swal.fire('Готово', 'Категория создана', 'success');
}

async function openSettings(cat, userId) {
    Swal.fire({title: 'Загрузка...', didOpen: () => Swal.showLoading()});
    const data = await apiCall('get_settings', { category: cat });
    document.getElementById('setCurrentCat').value = cat;
    document.getElementById('setCurrentUserId').value = userId || data.user_id || MY_USER_ID;
    document.getElementById('setCompany').value = data.company_name || '';
    document.getElementById('setTitle').value = data.widget_title || '';
    document.getElementById('setGreeting').value = data.greeting || '';
    document.getElementById('setPrompt').value = data.system_prompt || '';
    document.getElementById('setLearning').checked = (data.enable_learning == 1);
    Swal.close();
    document.getElementById('modalSettings').classList.add('active');
}

async function saveSettings() {
    const cat = document.getElementById('setCurrentCat').value;
    const userId = document.getElementById('setCurrentUserId').value;
    Swal.fire({title: 'Сохранение...', didOpen: () => Swal.showLoading()});
    const res = await apiCall('save_settings', {
        category: cat, user_id: userId,
        company_name: document.getElementById('setCompany').value,
        widget_title: document.getElementById('setTitle').value,
        greeting: document.getElementById('setGreeting').value,
        system_prompt: document.getElementById('setPrompt').value,
        enable_learning: document.getElementById('setLearning').checked ? 1 : 0
    });
    if (res.status === 'success') { Swal.fire('Готово', 'Настройки сохранены!', 'success'); closeModal('modalSettings'); loadCategories(); }
    else Swal.fire('Ошибка', res.message, 'error');
}

async function deleteCategory(cat, userId) {
    const result = await Swal.fire({ title: 'Удалить категорию?', text: 'Все файлы и настройки будут удалены!', icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Удалить', cancelButtonText: 'Отмена' });
    if (result.isConfirmed) {
        await apiCall('clear_category', { category: cat, user_id: userId });
        loadCategories();
        Swal.fire('Удалено', '', 'success');
    }
}

// === ФАЙЛЫ ===
let currentFileCat = '', currentFileUserId = 0;

async function openFiles(cat, userId) {
    currentFileCat = cat;
    currentFileUserId = userId;
    Swal.fire({title: 'Загрузка...', didOpen: () => Swal.showLoading()});
    const files = await apiCall('get_files_list', { category: cat, user_id: userId });
    Swal.close();
    const container = document.getElementById('filesListContent');
    if (!files.length) { container.innerHTML = '<div class="text-center text-slate-500 py-10">Нет загруженных файлов</div>'; }
    else {
        let html = '';
        files.forEach(f => {
            const safeSource = f.source.replace(/'/g, "\\'");
            html += `<div class="bg-slate-800 p-4 rounded-2xl flex justify-between items-center border border-slate-700 hover:border-slate-500 transition">
                <div>
                    <div class="font-bold text-white"><i class="fas fa-file-alt text-slate-500 mr-2"></i>${esc(f.source)}</div>
                    <div class="text-xs text-slate-500 mt-1">${f.chunks} фрагментов • ${f.last_updated}</div>
                </div>
                <div class="flex gap-2">
                    <button onclick="viewChunks('${cat}', '${safeSource}', ${userId})" class="bg-blue-600 hover:bg-blue-500 px-3 py-2 rounded-xl text-xs font-bold"><i class="fas fa-eye mr-1"></i>Текст</button>
                    <button onclick="deleteFile('${cat}', '${safeSource}', ${userId})" class="bg-red-900/50 hover:bg-red-600 px-3 py-2 rounded-xl text-xs font-bold"><i class="fas fa-trash"></i></button>
                </div>
            </div>`;
        });
        container.innerHTML = html;
    }
    document.getElementById('modalFiles').classList.add('active');
}

async function viewChunks(cat, source, userId) {
    document.getElementById('chunkFileName').innerText = source;
    document.getElementById('chunksListContent').innerHTML = '<div class="text-center py-10"><i class="fas fa-circle-notch fa-spin"></i> Загрузка...</div>';
    document.getElementById('modalChunks').classList.add('active');
    const chunks = await apiCall('get_chunks', { category: cat, source: source, user_id: userId });
    const container = document.getElementById('chunksListContent');
    if (!chunks.length) { container.innerHTML = '<div class="text-center text-slate-500">Нет текста</div>'; return; }
    let html = '';
    chunks.forEach((chunk, i) => {
        html += `<div class="bg-slate-900 p-4 rounded-xl border border-slate-800">
            <div class="flex justify-between items-center mb-2">
                <span class="text-xs font-bold text-blue-500 uppercase">Фрагмент #${i+1} (ID: ${chunk.id})</span>
                <span class="text-xs text-slate-600">${chunk.len} символов</span>
            </div>
            <div class="text-sm text-slate-300 font-mono whitespace-pre-wrap leading-relaxed">${esc(chunk.content)}</div>
        </div>`;
    });
    container.innerHTML = html;
}

async function deleteFile(cat, source, userId) {
    const result = await Swal.fire({ title: 'Удалить файл?', text: source, icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Удалить', cancelButtonText: 'Отмена' });
    if (result.isConfirmed) {
        await apiCall('delete_file', { category: cat, source: source, user_id: userId });
        openFiles(cat, userId);
        Swal.fire('Удалено', '', 'success');
    }
}

// === ВИДЖЕТ КОД ===
function openWidget(cat) {
    const baseUrl = window.location.href.split('?')[0];
    const link = baseUrl + '?view=chat&cat=' + cat;
    document.getElementById('widgetLink').innerText = link;
    document.getElementById('testLink').href = link;
    document.getElementById('codeFrame').value = `<iframe src="${link}" width="100%" height="600" frameborder="0" style="border-radius: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);"></iframe>`;
    const widgetCode = `<script>
(function() {
    var url = "${link}";
    var isMobile = window.innerWidth < 768;
    var btn = document.createElement('div');
    btn.style.cssText = "position:fixed;bottom:20px;right:20px;width:60px;height:60px;background:linear-gradient(135deg,#2563eb,#1d4ed8);border-radius:50%;cursor:pointer;z-index:9999;display:flex;align-items:center;justify-content:center;box-shadow:0 10px 25px rgba(0,0,0,0.5);transition:transform 0.2s;";
    btn.innerHTML = '<svg fill="white" viewBox="0 0 24 24" width="30" height="30"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/></svg>';
    btn.onmouseover = function(){this.style.transform='scale(1.1)'};
    btn.onmouseout = function(){this.style.transform='scale(1)'};
    var box = document.createElement('div');
    if (isMobile) {
        box.style.cssText = "position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100dvh;background:#0f172a;z-index:999999;display:none;overscroll-behavior:none;";
    } else {
        box.style.cssText = "position:fixed;bottom:90px;right:20px;width:350px;height:500px;background:#0f172a;border-radius:20px;z-index:9999;display:none;box-shadow:0 10px 50px rgba(0,0,0,0.5);overflow:hidden;border:1px solid rgba(255,255,255,0.1);";
    }
    var close = document.createElement('div');
    close.innerHTML = '&times;';
    close.style.cssText = "position:absolute;top:10px;right:15px;color:white;font-size:32px;line-height:32px;cursor:pointer;z-index:100;opacity:0.8;width:40px;height:40px;text-align:center;";
    close.onclick = function(e){ e.stopPropagation(); box.style.display='none'; };
    var frame = document.createElement('iframe');
    frame.src = url;
    frame.style.cssText = "width:100%;height:100%;border:none;";
    box.appendChild(close);
    box.appendChild(frame);
    document.body.appendChild(btn);
    document.body.appendChild(box);
    btn.onclick = function() {
        if(box.style.display === 'none') { box.style.display = 'block'; if (!frame.src || frame.src === '') frame.src = url; }
        else { box.style.display = 'none'; }
    };
})();
<\/script>`;
    document.getElementById('codeWidget').value = widgetCode;
    document.getElementById('modalWidget').classList.add('active');
}

// === ЗАГРУЗКА ЗНАНИЙ ===
async function loadUploadSelectors() {
    if (IS_ADMIN) {
        const clients = await apiCall('list_clients');
        const sel = document.getElementById('uploadClient');
        if (sel) {
            sel.innerHTML = '<option value="">Выберите клиента...</option>';
            sel.innerHTML += `<option value="${MY_USER_ID}">Суперадмин (я)</option>`;
            clients.forEach(c => sel.innerHTML += `<option value="${c.id}">${esc(c.username)}</option>`);
        }
    } else {
        loadClientCategories(MY_USER_ID);
    }
}

async function loadClientCategories(userId) {
    if (!userId) return;
    const cats = await apiCall('list_categories', { client_id: userId });
    const sel = document.getElementById('uploadCategory');
    sel.innerHTML = '<option value="">Выберите категорию...</option>';
    cats.forEach(c => sel.innerHTML += `<option value="${c.category}">${esc(c.company_name || c.category)}</option>`);
}

document.getElementById('importForm').addEventListener('submit', async function(e) {
    e.preventDefault();
    const cat = document.getElementById('uploadCategory').value;
    if (!cat) { Swal.fire('Ошибка', 'Выберите категорию', 'warning'); return; }
    const userId = IS_ADMIN ? (document.getElementById('uploadClient')?.value || MY_USER_ID) : MY_USER_ID;
    const btn = this.querySelector('button[type="submit"]');
    const origText = btn.innerText;
    btn.innerText = 'ЗАГРУЗКА...'; btn.disabled = true;
    try {
        const fd = new FormData(this);
        fd.append('action', 'import');
        fd.append('user_id', userId);
        const res = await fetch('api.php', { method: 'POST', body: fd });
        const data = await res.json();
        Swal.fire('Отчет', data.message, data.status === 'success' ? 'success' : 'warning');
    } catch(e) { Swal.fire('Ошибка', 'Не удалось загрузить', 'error'); }
    btn.innerText = origText; btn.disabled = false;
});

// === КЛИЕНТ: ДАШБОРД ===
async function loadDashboard() {
    if (IS_ADMIN) return;
    const data = await apiCall('get_dashboard');
    document.getElementById('headerBalance').textContent = parseFloat(data.balance).toFixed(2);
    const el = document.getElementById('dashboardContent');
    el.innerHTML = `
        <div class="glass p-6 rounded-2xl">
            <div class="text-slate-400 text-xs uppercase font-bold mb-2">Баланс</div>
            <div class="text-3xl font-bold ${data.balance > 0 ? 'text-emerald-400' : 'text-red-400'}">${parseFloat(data.balance).toFixed(2)} <span class="text-lg text-slate-500">RUB</span></div>
        </div>
        <div class="glass p-6 rounded-2xl">
            <div class="text-slate-400 text-xs uppercase font-bold mb-2">Сегодня</div>
            <div class="text-3xl font-bold text-blue-400">${data.today.requests}</div>
            <div class="text-xs text-slate-500 mt-1">${parseInt(data.today.tokens).toLocaleString()} токенов • ${parseFloat(data.today.spent).toFixed(4)} RUB</div>
        </div>
        <div class="glass p-6 rounded-2xl">
            <div class="text-slate-400 text-xs uppercase font-bold mb-2">Этот месяц</div>
            <div class="text-3xl font-bold text-purple-400">${data.month.requests}</div>
            <div class="text-xs text-slate-500 mt-1">${parseInt(data.month.tokens).toLocaleString()} токенов • ${parseFloat(data.month.spent).toFixed(4)} RUB</div>
        </div>
        <div class="glass p-6 rounded-2xl">
            <div class="text-slate-400 text-xs uppercase font-bold mb-2">Категорий</div>
            <div class="text-3xl font-bold text-yellow-400">${data.categories}</div>
            <div class="text-xs text-slate-500 mt-1">Всего потрачено: ${parseFloat(data.total_spent).toFixed(2)} RUB</div>
        </div>`;

    // Последние операции
    const hist = await apiCall('get_token_history', { limit: 10 });
    const opsEl = document.getElementById('recentOps');
    if (!hist.rows.length) { opsEl.innerHTML = '<div class="text-center text-slate-500 py-4">Нет операций</div>'; return; }
    let html = '<div class="overflow-x-auto"><table class="w-full text-xs"><thead><tr class="text-slate-500 uppercase tracking-wider"><th class="p-2 text-left">Дата</th><th class="p-2 text-left">Категория</th><th class="p-2 text-right">Модель</th><th class="p-2 text-right">Токены</th><th class="p-2 text-right">Стоимость</th></tr></thead><tbody>';
    hist.rows.forEach(r => {
        html += `<tr class="border-t border-slate-800"><td class="p-2 text-slate-400">${r.created_at}</td><td class="p-2">${r.category}</td><td class="p-2 text-right text-slate-400">${r.model_used || '-'}</td><td class="p-2 text-right">${(parseInt(r.input_tokens)+parseInt(r.output_tokens)).toLocaleString()}</td><td class="p-2 text-right font-mono text-red-400">-${parseFloat(r.cost_rub).toFixed(4)}</td></tr>`;
    });
    html += '</tbody></table></div>';
    opsEl.innerHTML = html;
}

// === КЛИЕНТ: ПОПОЛНЕНИЕ ===
function setTopupAmount(amount) {
    document.getElementById('topupAmount').value = amount;
}

async function doTopup() {
    const amount = document.getElementById('topupAmount').value;
    if (!amount || amount < 100) { Swal.fire('Ошибка', 'Минимальная сумма 100 рублей', 'warning'); return; }
    Swal.fire({title: 'Формирование ссылки...', didOpen: () => Swal.showLoading()});
    const res = await apiCall('init_client_topup', { amount: amount });
    Swal.close();
    if (res.status === 'success') {
        window.open(res.pay_url, '_blank');
        Swal.fire({ title: 'Ссылка на оплату', html: `<p>Если окно не открылось, перейдите по ссылке:</p><a href="${res.pay_url}" target="_blank" class="text-blue-500 underline break-all">${res.pay_url}</a>`, icon: 'info' });
    } else Swal.fire('Ошибка', res.message, 'error');
}

// === КЛИЕНТ: ИСТОРИЯ ===
async function showHistory(type) {
    const tokensBtn = document.getElementById('histTokensBtn');
    const paymentsBtn = document.getElementById('histPaymentsBtn');
    if (tokensBtn) { tokensBtn.className = type === 'tokens' ? 'bg-blue-600 px-4 py-2 rounded-xl text-sm font-bold' : 'bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold'; }
    if (paymentsBtn) { paymentsBtn.className = type === 'payments' ? 'bg-blue-600 px-4 py-2 rounded-xl text-sm font-bold' : 'bg-slate-800 px-4 py-2 rounded-xl text-sm font-bold'; }
    const container = document.getElementById('historyContent');
    container.innerHTML = '<div class="text-center text-slate-500 py-10"><i class="fas fa-circle-notch fa-spin"></i> Загрузка...</div>';

    if (type === 'tokens') {
        const data = await apiCall('get_token_history', { limit: 100 });
        if (!data.rows.length) { container.innerHTML = '<div class="text-center text-slate-500 py-10">Нет списаний</div>'; return; }
        let html = '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-slate-400 text-xs uppercase tracking-wider border-b border-slate-700"><th class="p-3 text-left">Дата</th><th class="p-3 text-left">Категория</th><th class="p-3">Тип</th><th class="p-3">Модель</th><th class="p-3 text-right">Input</th><th class="p-3 text-right">Output</th><th class="p-3 text-right">Стоимость</th></tr></thead><tbody>';
        data.rows.forEach(r => {
            html += `<tr class="border-b border-slate-800 hover:bg-slate-800/30"><td class="p-3 text-slate-400 text-xs">${r.created_at}</td><td class="p-3">${r.category}</td><td class="p-3 text-center"><span class="bg-slate-700 px-2 py-0.5 rounded text-xs">${r.request_type}</span></td><td class="p-3 text-center text-slate-400 text-xs">${r.model_used||'-'}</td><td class="p-3 text-right font-mono">${parseInt(r.input_tokens).toLocaleString()}</td><td class="p-3 text-right font-mono">${parseInt(r.output_tokens).toLocaleString()}</td><td class="p-3 text-right font-mono text-red-400">-${parseFloat(r.cost_rub).toFixed(4)}</td></tr>`;
        });
        html += `</tbody></table></div><div class="p-4 text-xs text-slate-500 text-right">Всего записей: ${data.total}</div>`;
        container.innerHTML = html;
    } else {
        const data = await apiCall('get_payment_history');
        if (!data.length) { container.innerHTML = '<div class="text-center text-slate-500 py-10">Нет платежей</div>'; return; }
        let html = '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-slate-400 text-xs uppercase tracking-wider border-b border-slate-700"><th class="p-3 text-left">Дата</th><th class="p-3 text-left">ID транзакции</th><th class="p-3 text-right">Сумма</th><th class="p-3 text-center">Статус</th></tr></thead><tbody>';
        data.forEach(r => {
            const statusClass = r.status === 'completed' ? 'text-emerald-400' : (r.status === 'pending' ? 'text-yellow-400' : 'text-red-400');
            const statusLabel = r.status === 'completed' ? 'Завершён' : (r.status === 'pending' ? 'Ожидание' : 'Ошибка');
            html += `<tr class="border-b border-slate-800"><td class="p-3 text-slate-400 text-xs">${r.created_at}</td><td class="p-3 font-mono text-xs">${r.transaction_id}</td><td class="p-3 text-right font-bold text-emerald-400">+${parseFloat(r.amount).toFixed(2)} ${r.currency}</td><td class="p-3 text-center"><span class="${statusClass} text-xs font-bold">${statusLabel}</span></td></tr>`;
        });
        html += '</tbody></table></div>';
        container.innerHTML = html;
    }
}

// === ТЕСТ-ЧАТ ===
async function loadTestChatCategories() {
    const extra = IS_ADMIN ? {} : { client_id: MY_USER_ID };
    const cats = await apiCall('list_categories', extra);
    const sel = document.getElementById('chatCategory');
    sel.innerHTML = '<option value="">Категория...</option>';
    cats.forEach(c => {
        const label = IS_ADMIN && c.owner_name ? `[${c.owner_name}] ${c.company_name || c.category}` : (c.company_name || c.category);
        sel.innerHTML += `<option value="${c.category}">${esc(label)}</option>`;
    });
}

function testConsole() {
    const question = document.getElementById('chatQuestion').value.trim();
    const category = document.getElementById('chatCategory').value;
    if (!question || !category) { Swal.fire('Ошибка', 'Выберите категорию и введите вопрос!', 'warning'); return; }
    const box = document.getElementById('chatOutput');
    box.innerHTML += `<div class="text-right mb-4"><div class="bg-blue-600 inline-block px-4 py-2 rounded-lg rounded-tr-none text-sm text-white max-w-[80%]">${esc(question)}</div></div>`;
    const loadId = 'loading-' + Date.now();
    box.innerHTML += `<div id="${loadId}" class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-slate-400 animate-pulse">Думаю...</div></div>`;
    box.scrollTop = box.scrollHeight;

    apiCall('ask', { question, category }).then(data => {
        document.getElementById(loadId)?.remove();
        let ans = data.choices ? data.choices[0].message.content : (data.message || 'Ошибка');
        ans = ans.replace(/\*\*(.*?)\*\*/g, '<b class="text-white font-bold">$1</b>').replace(/\n/g, '<br>');
        let billing = '';
        if (data._billing) {
            billing = `<div class="text-xs text-slate-600 mt-2 pt-2 border-t border-slate-700/30">${data._billing.model} • ${data._billing.input_tokens}+${data._billing.output_tokens} tok • -${data._billing.cost_rub} RUB</div>`;
        }
        box.innerHTML += `<div class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-white max-w-[80%] border border-slate-700 select-text">${ans}${billing}</div></div>`;
        box.scrollTop = box.scrollHeight;
        document.getElementById('chatQuestion').value = '';
    });
}

// =========================================================================
// JUDGE / MODERATION UI
// =========================================================================
let judgeCurrentFilter = 'pending';
let judgeCurrentPage = 1;
let judgeSelectedIds = new Set();

function judgeLoadStats() {
    apiCall('judge_stats', {}).then(data => {
        document.getElementById('statPending').textContent = data.pending ?? '-';
        document.getElementById('statApproved').textContent = data.approved ?? '-';
        document.getElementById('statRejected').textContent = data.rejected ?? '-';
        document.getElementById('statTotal').textContent = data.total ?? '-';
    });
}

function judgeLoadEntries(status, page) {
    judgeCurrentFilter = status ?? '';
    judgeCurrentPage = page || 1;
    judgeSelectedIds.clear();
    judgeUpdateBulkBar();

    // Update filter button styles
    ['Pending','Approved','Rejected','All'].forEach(s => {
        const btn = document.getElementById('judgeFilter' + s);
        if (btn) btn.className = btn.className.replace(/bg-amber-600|bg-emerald-600|bg-red-600|bg-blue-600/g, 'bg-slate-800');
    });
    const activeBtn = {
        'pending': 'judgeFilterPending',
        'approved': 'judgeFilterApproved',
        'rejected': 'judgeFilterRejected',
        '': 'judgeFilterAll'
    }[judgeCurrentFilter];
    const activeColor = {
        'pending': 'bg-amber-600',
        'approved': 'bg-emerald-600',
        'rejected': 'bg-red-600',
        '': 'bg-blue-600'
    }[judgeCurrentFilter];
    if (activeBtn) {
        const el = document.getElementById(activeBtn);
        if (el) el.className = el.className.replace('bg-slate-800', activeColor);
    }

    const params = { page: judgeCurrentPage, per_page: 20 };
    if (judgeCurrentFilter) params.status = judgeCurrentFilter;

    apiCall('judge_list', params).then(data => {
        const container = document.getElementById('judgeEntries');
        if (!data.items || data.items.length === 0) {
            container.innerHTML = '<div class="text-center text-slate-500 py-10">Нет записей</div>';
            document.getElementById('judgePagination').innerHTML = '';
            return;
        }

        container.innerHTML = data.items.map(entry => {
            const statusBadge = {
                'pending': '<span class="bg-amber-600/20 text-amber-400 text-xs px-2 py-1 rounded-lg">Ожидает</span>',
                'approved': '<span class="bg-emerald-600/20 text-emerald-400 text-xs px-2 py-1 rounded-lg">Одобрено</span>',
                'rejected': '<span class="bg-red-600/20 text-red-400 text-xs px-2 py-1 rounded-lg">Отклонено</span>'
            }[entry.status] || '';

            const question = esc(entry.question || '').substring(0, 120);
            const answer = esc(entry.answer || '').substring(0, 200);
            const date = entry.created_at || '';
            const category = esc(entry.category || '');
            const reviewer = entry.reviewed_by ? `<span class="text-xs text-slate-500 ml-2">by ${esc(entry.reviewed_by)}</span>` : '';

            const checkbox = entry.status === 'pending'
                ? `<input type="checkbox" class="judge-check mr-3" data-id="${entry.id}" onchange="judgeToggleSelect(this)">`
                : '';

            const actions = entry.status === 'pending' ? `
                <div class="flex gap-2 mt-3">
                    <button onclick="judgeApproveEntry(${entry.id})" class="bg-emerald-600 hover:bg-emerald-500 px-3 py-1.5 rounded-lg text-xs font-bold transition">
                        <i class="fas fa-check mr-1"></i>Одобрить
                    </button>
                    <button onclick="judgeRejectEntry(${entry.id})" class="bg-red-600 hover:bg-red-500 px-3 py-1.5 rounded-lg text-xs font-bold transition">
                        <i class="fas fa-times mr-1"></i>Отклонить
                    </button>
                    <button onclick="judgeViewEntry(${entry.id})" class="bg-blue-600 hover:bg-blue-500 px-3 py-1.5 rounded-lg text-xs font-bold transition">
                        <i class="fas fa-eye mr-1"></i>Детали
                    </button>
                </div>
            ` : `
                <div class="flex gap-2 mt-3">
                    <button onclick="judgeViewEntry(${entry.id})" class="bg-slate-700 hover:bg-slate-600 px-3 py-1.5 rounded-lg text-xs font-bold transition">
                        <i class="fas fa-eye mr-1"></i>Детали
                    </button>
                </div>
            `;

            return `
                <div class="bg-slate-800/50 p-5 rounded-2xl border border-slate-700/30 hover:border-slate-600/50 transition">
                    <div class="flex items-start">
                        ${checkbox}
                        <div class="flex-1">
                            <div class="flex justify-between items-center mb-2">
                                <div class="flex items-center gap-2">
                                    ${statusBadge}
                                    <span class="text-xs text-slate-500">${category}</span>
                                    ${reviewer}
                                </div>
                                <span class="text-xs text-slate-600">${date}</span>
                            </div>
                            <div class="text-sm text-blue-300 mb-1"><i class="fas fa-question-circle mr-1"></i>${question}${question.length >= 120 ? '...' : ''}</div>
                            <div class="text-sm text-slate-300">${answer}${answer.length >= 200 ? '...' : ''}</div>
                            ${entry.judge_comment ? `<div class="text-xs text-slate-500 mt-2 italic"><i class="fas fa-comment mr-1"></i>${esc(entry.judge_comment)}</div>` : ''}
                            ${actions}
                        </div>
                    </div>
                </div>
            `;
        }).join('');

        // Pagination
        const pagination = document.getElementById('judgePagination');
        if (data.pages > 1) {
            let html = '';
            for (let p = 1; p <= data.pages; p++) {
                const cls = p === data.page ? 'bg-blue-600' : 'bg-slate-800 hover:bg-slate-700';
                html += `<button onclick="judgeLoadEntries('${judgeCurrentFilter}', ${p})" class="${cls} w-10 h-10 rounded-xl text-sm font-bold">${p}</button>`;
            }
            pagination.innerHTML = html;
        } else {
            pagination.innerHTML = '';
        }
    });

    judgeLoadStats();
}

function judgeToggleSelect(el) {
    const id = el.dataset.id;
    if (el.checked) judgeSelectedIds.add(id);
    else judgeSelectedIds.delete(id);
    judgeUpdateBulkBar();
}

function judgeUpdateBulkBar() {
    const bar = document.getElementById('judgeBulk');
    const cnt = document.getElementById('judgeSelectedCount');
    if (judgeSelectedIds.size > 0) {
        bar.classList.remove('hidden');
        cnt.textContent = `Выбрано: ${judgeSelectedIds.size}`;
    } else {
        bar.classList.add('hidden');
    }
}

function judgeApproveEntry(id) {
    Swal.fire({
        title: 'Одобрить запись?',
        text: 'Вы можете отредактировать ответ перед одобрением',
        input: 'textarea',
        inputLabel: 'Отредактированный ответ (оставьте пустым для оригинала)',
        inputPlaceholder: 'Новый текст ответа...',
        showCancelButton: true,
        confirmButtonText: 'Одобрить',
        cancelButtonText: 'Отмена',
        confirmButtonColor: '#059669',
    }).then(result => {
        if (result.isConfirmed) {
            const params = { id };
            if (result.value) params.edited_answer = result.value;
            apiCall('judge_approve', params).then(data => {
                Swal.fire('Готово', data.message || 'Запись одобрена', 'success');
                judgeLoadEntries(judgeCurrentFilter, judgeCurrentPage);
            });
        }
    });
}

function judgeRejectEntry(id) {
    Swal.fire({
        title: 'Отклонить запись?',
        input: 'text',
        inputLabel: 'Причина отклонения',
        inputPlaceholder: 'Укажите причину...',
        showCancelButton: true,
        confirmButtonText: 'Отклонить',
        cancelButtonText: 'Отмена',
        confirmButtonColor: '#dc2626',
    }).then(result => {
        if (result.isConfirmed) {
            apiCall('judge_reject', { id, reason: result.value || '' }).then(data => {
                Swal.fire('Готово', data.message || 'Запись отклонена', 'success');
                judgeLoadEntries(judgeCurrentFilter, judgeCurrentPage);
            });
        }
    });
}

function judgeViewEntry(id) {
    apiCall('judge_get', { id }).then(entry => {
        if (!entry || entry.status === 'error') {
            Swal.fire('Ошибка', entry.message || 'Не найдено', 'error');
            return;
        }
        const modal = document.getElementById('judgeModal');
        const content = document.getElementById('judgeModalContent');

        const statusColor = { 'pending': 'text-amber-400', 'approved': 'text-emerald-400', 'rejected': 'text-red-400' }[entry.status] || '';

        content.innerHTML = `
            <div class="space-y-4">
                <div class="flex gap-4 text-sm">
                    <span class="${statusColor} font-bold uppercase">${entry.status}</span>
                    <span class="text-slate-500">${entry.category || ''}</span>
                    <span class="text-slate-500">${entry.created_at || ''}</span>
                    ${entry.reviewed_by ? `<span class="text-slate-500">by ${esc(entry.reviewed_by)}</span>` : ''}
                </div>

                <div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Вопрос</h4>
                    <div class="bg-slate-800 p-4 rounded-xl text-sm">${esc(entry.question || '')}</div>
                </div>

                <div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Ответ</h4>
                    <div class="bg-slate-800 p-4 rounded-xl text-sm">${esc(entry.answer || '')}</div>
                </div>

                ${entry.edited_answer ? `<div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Отредактированный ответ</h4>
                    <div class="bg-emerald-900/30 p-4 rounded-xl text-sm border border-emerald-700/30">${esc(entry.edited_answer)}</div>
                </div>` : ''}

                ${entry.cleaned_text ? `<div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Очищенный текст (для эмбеддинга)</h4>
                    <div class="bg-slate-950 p-4 rounded-xl text-xs font-mono text-slate-400 max-h-40 overflow-y-auto">${esc(entry.cleaned_text)}</div>
                </div>` : ''}

                ${entry.source_context ? `<div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Контекст (источник)</h4>
                    <div class="bg-slate-950 p-4 rounded-xl text-xs font-mono text-slate-400 max-h-40 overflow-y-auto">${esc(entry.source_context)}</div>
                </div>` : ''}

                ${entry.judge_comment ? `<div>
                    <h4 class="text-xs text-slate-500 uppercase mb-1 font-bold">Комментарий</h4>
                    <div class="bg-slate-800 p-4 rounded-xl text-sm italic">${esc(entry.judge_comment)}</div>
                </div>` : ''}

                ${entry.status === 'pending' ? `
                <div class="flex gap-3 pt-4 border-t border-slate-700/30">
                    <button onclick="judgeCloseModal(); judgeApproveEntry(${entry.id})" class="bg-emerald-600 hover:bg-emerald-500 px-6 py-2.5 rounded-xl font-bold transition">
                        <i class="fas fa-check mr-2"></i>Одобрить
                    </button>
                    <button onclick="judgeCloseModal(); judgeRejectEntry(${entry.id})" class="bg-red-600 hover:bg-red-500 px-6 py-2.5 rounded-xl font-bold transition">
                        <i class="fas fa-times mr-2"></i>Отклонить
                    </button>
                </div>
                ` : ''}
            </div>
        `;
        modal.classList.remove('hidden');
    });
}

function judgeCloseModal() {
    document.getElementById('judgeModal').classList.add('hidden');
}

function judgeBulkApprove() {
    if (judgeSelectedIds.size === 0) return;
    Swal.fire({
        title: `Одобрить ${judgeSelectedIds.size} записей?`,
        showCancelButton: true,
        confirmButtonText: 'Одобрить все',
        cancelButtonText: 'Отмена',
        confirmButtonColor: '#059669',
    }).then(result => {
        if (result.isConfirmed) {
            apiCall('judge_bulk_approve', { ids: JSON.stringify([...judgeSelectedIds]) }).then(data => {
                Swal.fire('Готово', `Одобрено: ${data.approved || 0}, Ошибок: ${data.errors || 0}`, 'success');
                judgeLoadEntries(judgeCurrentFilter, judgeCurrentPage);
            });
        }
    });
}

function judgeBulkReject() {
    if (judgeSelectedIds.size === 0) return;
    Swal.fire({
        title: `Отклонить ${judgeSelectedIds.size} записей?`,
        input: 'text',
        inputLabel: 'Причина',
        showCancelButton: true,
        confirmButtonText: 'Отклонить все',
        cancelButtonText: 'Отмена',
        confirmButtonColor: '#dc2626',
    }).then(result => {
        if (result.isConfirmed) {
            apiCall('judge_bulk_reject', { ids: JSON.stringify([...judgeSelectedIds]), reason: result.value || '' }).then(data => {
                Swal.fire('Готово', `Отклонено: ${data.rejected || 0}, Ошибок: ${data.errors || 0}`, 'success');
                judgeLoadEntries(judgeCurrentFilter, judgeCurrentPage);
            });
        }
    });
}

// === УТИЛИТЫ ===
function esc(str) {
    if (!str) return '';
    const div = document.createElement('div');
    div.textContent = str;
    return div.innerHTML;
}

// === ИНИЦИАЛИЗАЦИЯ ===
document.addEventListener('DOMContentLoaded', () => {
    if (IS_ADMIN) { loadClients(); }
    else { loadDashboard(); }
});
</script>
</body>
</html>
