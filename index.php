<?php
/**
 * =========================================================================
 * AI HUB PRO VERSION 44.0 - THE LOGIC PERFECTION (FINAL PRODUCTION)
 * =========================================================================
 * ФИНАЛЬНАЯ НАСТРОЙКА ЛОГИКИ (RAG):
 * 1. PURE RAG: Если поиск по базе не дал результатов, в ИИ отправляется 
 * пустой контекст. Нейросеть сама решает, как отвечать (не галлюцинирует
 * на основе случайных файлов).
 * 2. DEBUG FALLBACK: Механизм "показать последние файлы" перенесен только
 * в режим ошибки (когда нет денег на API), чтобы вы видели, что БД жива.
 * 3. STABLE UI: Сохранен весь визуальный стиль и адаптивность v43.0.
 * * Автор: Alexander Ivanchin AI System
 * Лицензия: Enterprise Production Ready
 * =========================================================================
 */

// 1. СИСТЕМНОЕ ЯДРО
ob_start();
session_start();

// В продакшене скрываем ошибки от браузера, пишем в лог
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// ЗАГОЛОВКИ БЕЗОПАСНОСТИ (CORS + IFRAME)
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Allow-Headers: *");
header("Access-Control-Allow-Credentials: true");
header_remove("X-Frame-Options"); 
header("Content-Security-Policy: frame-ancestors *"); 

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    while (ob_get_level()) ob_end_clean();
    http_response_code(200);
    exit;
}

// Лимиты
ini_set('upload_max_filesize', '512M');
ini_set('post_max_size', '512M');
ini_set('max_file_uploads', '500');
ini_set('memory_limit', '2048M');
set_time_limit(3600);

// 2. КОНФИГУРАЦИЯ
$admin_login = 'admin';
$admin_pass = 'sA3rM3fI0f';
$db_config = ['host'=>'localhost', 'user'=>'airag', 'pass'=>'sA3rM3fI0f', 'name'=>'airag'];
$deepseek_key = 'sk-e324aa032b524a4dbedb23f4269d1656';

$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
$BASE_URL = $protocol . "://" . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'];

// 3. УТИЛИТЫ
function safeJsonExit($data, $code = 200) {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    exit;
}

function normalizeCategory($cat) {
    if (!$cat) return 'default_knowledge';
    return preg_replace('/[^a-z0-9_]/', '', mb_strtolower(trim($cat)));
}

function cleanText($text) {
    $text = mb_convert_encoding($text, 'UTF-8', 'auto');
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', trim($text));
}

// ПАРСЕРЫ
function parseDocx($f){$c='';$z=new ZipArchive;if($z->open($f)===TRUE){if(($i=$z->locateName('word/document.xml'))!==false){$d=$z->getFromIndex($i);$c=strip_tags(str_replace(['</w:p>','<w:br/>','</w:r>'],["\n","\n"," "],$d));}$z->close();}return cleanText($c);}
function parsePdf($f){$o=shell_exec("pdftotext -enc UTF-8 -layout ".escapeshellarg($f)." -");if($o&&strlen(trim($o))>20)return cleanText($o);$d=@file_get_contents($f);$c="";if(preg_match_all("/\/FlateDecode.*?>\s*stream(.*?)endstream/ms",$d,$m)){foreach($m[1] as $s){$c.=@gzuncompress(trim($s));}}if(strlen($c)<50)$c=preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/','',$d);return cleanText($c);}

// 4. ПОДКЛЮЧЕНИЕ К БАЗЕ
$db = null;
$db_error = null;
try {
    $db = new mysqli($db_config['host'], $db_config['user'], $db_config['pass'], $db_config['name']);
    if ($db->connect_error) throw new Exception($db->connect_error);
    $db->set_charset("utf8mb4");
    $db->query("SET NAMES utf8mb4");
    
    $db->query("CREATE TABLE IF NOT EXISTS `ai_knowledge_base` (`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `category` VARCHAR(50), `content` LONGTEXT, `source` VARCHAR(255), `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FULLTEXT KEY `content_search` (`content`)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
    $db->query("CREATE TABLE IF NOT EXISTS `ai_category_settings` (`category` VARCHAR(50) PRIMARY KEY, `system_prompt` TEXT, `greeting` TEXT) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
} catch (Exception $e) { $db_error = $e->getMessage(); }

// =========================================================================
// 5. ВИДЖЕТ ЧАТА (PUBLIC IFRAME)
// =========================================================================
if (isset($_GET['view']) && $_GET['view'] === 'chat') {
    while (ob_get_level()) ob_end_clean(); 

    if ($db_error) {
        die("<html><body style='background:#0f172a;color:#f87171;display:flex;justify-content:center;align-items:center;height:100vh;font-family:sans-serif;text-align:center;'><h3>Service Unavailable</h3><p>Database connection lost.</p></body></html>");
    }

    $cat = normalizeCategory($_GET['cat'] ?? 'default');
    $greet = "Здравствуйте! Я ваш ИИ-эксперт. Готов ответить на вопросы.";
    
    if ($db) {
        try {
            $res = $db->query("SELECT greeting FROM ai_category_settings WHERE category = '$cat'");
            if ($res && $row = $res->fetch_assoc()) {
                if (!empty($row['greeting'])) $greet = $row['greeting'];
            }
        } catch (Exception $e) { /* Fallback */ }
    }
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
        <title>AI Assistant</title>
        <script src="https://cdn.tailwindcss.com"></script>
        <script src="https://telegram.org/js/telegram-web-app.js"></script>
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <style>
            html, body { height: 100%; margin: 0; padding: 0; background-color: #0f172a !important; color: white !important; font-family: sans-serif; overflow: hidden; }
            .chat-container { display: flex; flex-direction: column; height: 100%; }
            .messages { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 12px; }
            .msg { max-width: 85%; padding: 12px 16px; border-radius: 16px; font-size: 15px; line-height: 1.4; animation: fadeIn 0.3s; }
            .msg-ai { align-self: flex-start; background: #1e293b; border: 1px solid #334155; color: #e2e8f0; }
            .msg-user { align-self: flex-end; background: #2563eb; color: white; }
            @keyframes fadeIn { from{opacity:0;transform:translateY(5px)} to{opacity:1;transform:translateY(0)} }
            ::-webkit-scrollbar { width: 4px; } ::-webkit-scrollbar-thumb { background: #334155; border-radius: 10px; }
            #preloader { position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: #0f172a; z-index: 50; display: flex; align-items: center; justify-content: center; color: #64748b; font-size: 12px; letter-spacing: 2px; text-transform: uppercase; transition: opacity 0.5s; }
        </style>
    </head>
    <body>
        <div id="preloader"><i class="fas fa-circle-notch fa-spin text-2xl mb-4 text-blue-500"></i></div>

        <div class="chat-container">
            <header class="p-4 bg-slate-900 border-b border-white/10 flex justify-between items-center shadow-md z-10 shrink-0">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 bg-blue-600 rounded-full flex items-center justify-center text-white"><i class="fas fa-robot"></i></div>
                    <div>
                        <div class="font-bold text-sm text-white tracking-wide">AI EXPERT</div>
                        <div class="text-[10px] text-green-400 flex items-center gap-1"><span class="w-1.5 h-1.5 bg-green-400 rounded-full"></span> Online</div>
                    </div>
                </div>
                <button onclick="location.reload()" class="text-slate-500 hover:text-white p-2"><i class="fas fa-sync-alt"></i></button>
            </header>

            <div id="box" class="messages">
                <div class="msg msg-ai"><?php echo nl2br(htmlspecialchars($greet)); ?></div>
            </div>

            <div class="p-4 bg-slate-900 border-t border-white/10 flex gap-2 shrink-0">
                <textarea id="q" rows="1" class="flex-grow bg-slate-800 border-none rounded-xl px-4 py-3 text-white focus:ring-2 focus:ring-blue-500 resize-none outline-none" placeholder="Вопрос..." style="min-height:44px;max-height:100px" oninput="this.style.height='';this.style.height=this.scrollHeight+'px'"></textarea>
                <button onclick="send()" id="btn" class="w-12 h-11 bg-blue-600 rounded-xl flex items-center justify-center text-white shadow-lg flex-shrink-0 hover:bg-blue-500"><i class="fas fa-paper-plane"></i></button>
            </div>
        </div>

        <script>
            window.onload = function() {
                const loader = document.getElementById('preloader');
                loader.style.opacity = '0';
                setTimeout(() => loader.remove(), 500);
            };

            if(window.Telegram && window.Telegram.WebApp) { window.Telegram.WebApp.ready(); window.Telegram.WebApp.expand(); }

            const cat = "<?php echo $cat; ?>";
            
            async function send() {
                const i = document.getElementById('q'), b = document.getElementById('box'), btn = document.getElementById('btn');
                if(!i.value.trim()) return;
                const q = i.value; i.value=''; 
                
                b.innerHTML += `<div class="msg msg-user">${q.replace(/\n/g, '<br>')}</div>`;
                b.scrollTop = b.scrollHeight;
                btn.disabled = true;

                const lid = 'l'+Date.now();
                b.innerHTML += `<div id="${lid}" class="msg msg-ai text-slate-400 italic text-xs">...</div>`;
                b.scrollTop = b.scrollHeight;

                try {
                    const fd = new FormData();
                    fd.append('action', 'ask');
                    fd.append('question', q);
                    fd.append('category', cat);

                    const res = await fetch('index.php', { method: 'POST', body: fd });
                    const raw = await res.text();
                    
                    let data;
                    try { data = JSON.parse(raw); } 
                    catch(e) { throw new Error("Server Error"); }

                    document.getElementById(lid).remove();

                    if(data.error_api) {
                        b.innerHTML += `<div class="msg msg-ai border border-yellow-600/30 text-yellow-100">
                            <div class="text-[10px] text-yellow-500 font-bold mb-1 uppercase tracking-wider">
                                <i class="fas fa-database mr-1"></i> Режим диагностики
                            </div>
                            <p class="text-xs mb-2">Ответ API недоступен (баланс). Найденный в базе контекст:</p>
                            ${data.debug_context.replace(/\n/g, '<br>')}
                        </div>`;
                    } else if(data.status === 'error') {
                        b.innerHTML += `<div class="msg msg-ai text-red-400">Ошибка: ${data.message}</div>`;
                    } else {
                        b.innerHTML += `<div class="msg msg-ai">${data.choices[0].message.content.replace(/\n/g, '<br>')}</div>`;
                    }
                } catch(e) {
                    document.getElementById(lid)?.remove();
                    b.innerHTML += `<div class="msg msg-ai text-red-400">Ошибка: ${e.message}</div>`;
                } finally {
                    btn.disabled = false;
                    b.scrollTop = b.scrollHeight;
                }
            }
            document.getElementById('q').onkeypress = (e) => {
                if(e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    send();
                }
            };
        </script>
    </body>
    </html>
    <?php
    exit;
}

// -------------------------------------------------------------------------
// 6. API BACKEND
// -------------------------------------------------------------------------
if (isset($_POST['action'])) {
    if ($db_error) safeJsonExit(['status'=>'error', 'message'=>'DB Error: '.$db_error], 500);

    $action = $_POST['action'];
    $cat = normalizeCategory($_POST['category'] ?? 'default');
    $is_logged = isset($_SESSION['auth']) && $_SESSION['auth'];
    $allowed = $is_logged || ($action === 'ask');
    if (!$allowed) safeJsonExit(['error'=>'Unauthorized'], 403);

    // ASK AI (LOGIC PERFECTION)
    if ($action === 'ask') {
        $q = $db->real_escape_string($_POST['question']);
        
        // 1. Промпт
        $sys_p = "";
        try {
            $row = $db->query("SELECT system_prompt FROM ai_category_settings WHERE category='$cat'")->fetch_assoc();
            $sys_p = $row['system_prompt'] ?? "";
        } catch(Exception $e) {}
        
        // 2. Поиск по релевантности (MATCH)
        $res = $db->query("SELECT content FROM ai_knowledge_base WHERE category='$cat' AND MATCH(content) AGAINST('$q') LIMIT 8");
        $ctx = "";
        
        if ($res && $res->num_rows > 0) {
            while($r=$res->fetch_assoc()) $ctx .= cleanText($r['content'])."\n\n";
        }
        
        // ВАЖНО: Если контекст пустой, мы отправляем пустоту. Нейросеть ответит "не знаю" или по общим знаниям.
        // Мы НЕ подгружаем случайные чанки, если DeepSeek работает.
        
        $ch = curl_init('https://api.deepseek.com/v1/chat/completions');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'Authorization: Bearer '.$deepseek_key]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
            'model'=>'deepseek-chat', 
            'messages'=>[['role'=>'system','content'=>"Context:\n$ctx\nRules:$sys_p"],['role'=>'user','content'=>$q]], 
            'temperature'=>0.3
        ]));
        $out = curl_exec($ch); $info = curl_getinfo($ch); curl_close($ch);
        
        // ТОЛЬКО ЕСЛИ API ОШИБСЯ (БАЛАНС 0) -> ЗАПУСКАЕМ РЕЗЕРВНЫЙ ПОИСК ДЛЯ ДЕБАГА
        if($info['http_code']!=200) {
            $fallback = $ctx;
            if (!$fallback) {
                 // Если поиска не было, но API упал, покажем последние записи, чтобы админ видел, что база не пуста
                 $res_fallback = $db->query("SELECT content FROM ai_knowledge_base WHERE category='$cat' ORDER BY id DESC LIMIT 3");
                 if ($res_fallback) {
                     $fallback = "--- (ПОИСК НЕ ДАЛ РЕЗУЛЬТАТОВ, ПОКАЗЫВАЮ ПОСЛЕДНИЕ ЗАГРУЗКИ ДЛЯ ТЕСТА) ---\n";
                     while($r=$res_fallback->fetch_assoc()) $fallback .= cleanText($r['content'])."\n\n";
                 }
            }
            safeJsonExit(['error_api'=>true, 'debug_context'=>$fallback ?: "База знаний пуста.", 'raw'=>json_decode($out)]);
        }
        
        safeJsonExit(json_decode($out));
    }

    // ADMIN: IMPORT
    if ($action === 'import') {
        $count = 0;
        if (!empty($_FILES['files']['name'][0])) {
            foreach ($_FILES['files']['tmp_name'] as $k => $tmp) {
                if ($_FILES['files']['error'][$k]!==0) continue;
                $name = $_FILES['files']['name'][$k];
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $src = $db->real_escape_string($name);
                $txt = "";
                if ($ext=='pdf') $txt = parsePdf($tmp);
                elseif ($ext=='docx') $txt = parseDocx($tmp);
                else $txt = @file_get_contents($tmp);
                
                $txt = cleanText($txt);
                if (strlen($txt) > 10) {
                    $len = mb_strlen($txt); $sz = 2000;
                    for($i=0; $i<$len; $i+=$sz-300) {
                        $c = $db->real_escape_string(mb_substr($txt, $i, $sz));
                        $db->query("INSERT INTO ai_knowledge_base (category,content,source) VALUES ('$cat','$c','$src')");
                        $count++;
                    }
                }
            }
        }
        if (!empty($_POST['content'])) {
            $txt = cleanText($_POST['content']);
            $len = mb_strlen($txt); $sz = 2000; $src = "manual_".date('H:i');
            for($i=0; $i<$len; $i+=$sz-300) {
                $c = $db->real_escape_string(mb_substr($txt, $i, $sz));
                $db->query("INSERT INTO ai_knowledge_base (category,content,source) VALUES ('$cat','$c','$src')");
                $count++;
            }
        }
        safeJsonExit(['status'=>'success', 'message'=>"Импорт: $count фрагментов"]);
    }
    
    // ADMIN: SETTINGS
    if ($action === 'get_settings') {
        $r=$db->query("SELECT * FROM ai_category_settings WHERE category='$cat'")->fetch_assoc();
        safeJsonExit(['prompt'=>$r['system_prompt']??'', 'greeting'=>$r['greeting']??'']);
    }
    if ($action === 'save_settings') {
        $p=$db->real_escape_string($_POST['prompt']); $g=$db->real_escape_string($_POST['greeting']);
        $db->query("INSERT INTO ai_category_settings (category,system_prompt,greeting) VALUES ('$cat','$p','$g') ON DUPLICATE KEY UPDATE system_prompt='$p', greeting='$g'");
        safeJsonExit(['status'=>'success']);
    }

    // ADMIN: FILES
    if ($action === 'get_files_list') {
        $d=[]; $r=$db->query("SELECT source, COUNT(*) c, MAX(created_at) d FROM ai_knowledge_base WHERE category='$cat' GROUP BY source ORDER BY d DESC");
        while($row=$r->fetch_assoc()) $d[]=['source'=>$row['source'], 'chunks'=>$row['c'], 'date'=>$row['d']];
        safeJsonExit($d);
    }
    if ($action === 'get_file_content') {
        $src = $db->real_escape_string($_POST['source']);
        $d=[]; $r=$db->query("SELECT id, content, created_at FROM ai_knowledge_base WHERE category='$cat' AND source='$src' ORDER BY id ASC");
        while($row=$r->fetch_assoc()) { 
            $row['content'] = cleanText($row['content']); 
            $d[]=$row; 
        }
        safeJsonExit($d);
    }
    if ($action === 'delete_file') {
        $src = $db->real_escape_string($_POST['source']);
        $db->query("DELETE FROM ai_knowledge_base WHERE category='$cat' AND source='$src'");
        safeJsonExit(['status'=>'success']);
    }
    if ($action === 'clear_category') {
        $db->query("DELETE FROM ai_knowledge_base WHERE category='$cat'");
        $db->query("DELETE FROM ai_category_settings WHERE category='$cat'");
        safeJsonExit(['status'=>'success']);
    }
}

// -------------------------------------------------------------------------
// 7. АДМИНКА (LOGIN & DASHBOARD)
// -------------------------------------------------------------------------
if (isset($_POST['login_action'])) {
    if ($_POST['user'] === $admin_login && $_POST['pass'] === $admin_pass) {
        $_SESSION['auth'] = true; header("Location: index.php"); exit;
    } else $l_err = "Неверно";
}

if (!isset($_SESSION['auth']) || !$_SESSION['auth']): ?>
<!DOCTYPE html><html lang="ru"><head><meta charset="UTF-8"><title>Login</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="bg-slate-950 flex items-center justify-center h-screen text-white">
    <form method="POST" class="bg-slate-900 p-12 rounded-[4rem] border border-slate-800 shadow-2xl w-[450px] text-center">
        <h2 class="text-3xl font-black mb-8 tracking-widest text-blue-500">AI HUB LOGIN</h2>
        <?php if(isset($l_err)) echo "<div class='text-red-500 mb-6'>$l_err</div>"; ?>
        <input type="hidden" name="login_action" value="1">
        <input name="user" placeholder="Login" class="w-full mb-6 p-5 bg-slate-800 rounded-2xl outline-none text-white font-bold shadow-inner">
        <input type="password" name="pass" placeholder="Password" class="w-full mb-8 p-5 bg-slate-800 rounded-2xl outline-none text-white font-bold shadow-inner">
        <button class="w-full bg-blue-600 py-6 rounded-2xl font-black hover:bg-blue-500 tracking-widest uppercase shadow-xl">ВХОД</button>
    </form>
</body></html>
<?php exit; endif; ?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8"><title>Admin 44.0</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;700;900&display=swap" rel="stylesheet">
    <style>
        body { background: #0f172a; color: white; font-family: 'Inter', sans-serif; }
        .glass { background: rgba(30,41,59,0.7); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.05); }
        .modal { display: none; position: fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.9); z-index:9999; justify-content:center; align-items:center; }
        .flex-modal { display: flex !important; }
        .btn-act { width: 40px; height: 40px; display: flex; align-items: center; justify-content: center; background: rgba(255,255,255,0.1); border-radius: 10px; cursor: pointer; transition: 0.2s; }
        .btn-act:hover { background: rgba(255,255,255,0.2); transform: scale(1.1); }
    </style>
</head>
<body class="p-8">
    <div class="max-w-7xl mx-auto">
        <header class="flex justify-between items-center mb-16">
            <div><h1 class="text-6xl font-black tracking-tighter text-blue-500">AI HUB 44.0</h1><p class="text-xs text-slate-500 tracking-[0.5em] font-bold mt-2 uppercase">Logic Perfection</p></div>
            <a href="?logout=1" class="text-slate-500 hover:text-white text-xs font-bold uppercase bg-slate-800 px-8 py-4 rounded-xl">LOGOUT</a>
        </header>

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8 mb-16">
            <?php 
            if($db) {
                $res = $db->query("SELECT category, COUNT(*) c, MAX(created_at) d FROM ai_knowledge_base GROUP BY category");
                while($row = $res->fetch_assoc()): 
            ?>
            <div class="glass p-8 rounded-[3rem] border-l-4 border-blue-500 hover:-translate-y-2 transition-transform">
                <div class="flex justify-between items-start mb-6">
                    <h3 class="text-xs font-black text-slate-400 uppercase tracking-widest truncate w-24"><?php echo $row['category']; ?></h3>
                    <div class="flex gap-2">
                        <button onclick="openSet('<?php echo $row['category']; ?>')" class="btn-act text-yellow-500"><i class="fas fa-cog"></i></button>
                        <button onclick="openWid('<?php echo $row['category']; ?>')" class="btn-act text-green-500"><i class="fas fa-rocket"></i></button>
                        <button onclick="openFil('<?php echo $row['category']; ?>')" class="btn-act text-blue-400"><i class="fas fa-folder"></i></button>
                        <button onclick="wipeCat('<?php echo $row['category']; ?>')" class="btn-act text-red-500"><i class="fas fa-trash"></i></button>
                    </div>
                </div>
                <div class="text-5xl font-black"><?php echo $row['c']; ?> <span class="text-xs font-normal text-slate-500">chunks</span></div>
                <div class="text-[10px] text-slate-600 font-bold mt-4 pt-4 border-t border-white/5 uppercase tracking-widest"><?php echo $row['d']; ?></div>
            </div>
            <?php endwhile; } ?>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
            <!-- IMPORT -->
            <section class="glass p-12 rounded-[4rem]">
                <h2 class="text-2xl font-black mb-8 text-blue-400 uppercase tracking-widest">ИМПОРТ ДАННЫХ</h2>
                <form id="formImp" class="space-y-8">
                    <input type="hidden" name="action" value="import">
                    <input name="category" placeholder="ID Категории" required class="w-full bg-slate-900 border-none p-6 rounded-2xl text-white font-bold text-lg shadow-inner focus:ring-2 ring-blue-500 transition-all">
                    
                    <div class="border-2 border-dashed border-slate-700 rounded-[3rem] p-10 text-center hover:border-blue-500 transition-colors cursor-pointer relative bg-slate-900/30">
                        <i class="fas fa-file-upload text-4xl text-slate-600 mb-4"></i>
                        <input type="file" name="files[]" multiple class="absolute inset-0 w-full h-full opacity-0 cursor-pointer">
                        <p class="text-xs text-slate-400 font-bold uppercase tracking-widest">PDF, DOCX, TXT</p>
                    </div>

                    <textarea name="content" rows="4" placeholder="Текст вручную..." class="w-full bg-slate-900 border-none p-6 rounded-2xl text-sm focus:ring-2 ring-blue-500 transition-all shadow-inner custom-scroll"></textarea>
                    <button class="w-full bg-blue-600 py-6 rounded-3xl font-black hover:bg-blue-500 shadow-xl transition-all uppercase tracking-widest text-lg">ЗАПУСТИТЬ ОБУЧЕНИЕ</button>
                </form>
            </section>
            
            <!-- TEST CHAT -->
            <section class="glass p-12 rounded-[4rem]">
                <h2 class="text-2xl font-black mb-8 text-purple-400 uppercase tracking-widest">ТЕСТОВЫЙ ТЕРМИНАЛ</h2>
                <div id="conOut" class="h-80 overflow-y-auto mb-8 bg-slate-900/50 rounded-[3rem] p-8 text-sm space-y-6 custom-scroll border border-slate-800 shadow-inner">
                    <div class="text-center text-slate-600 text-xs uppercase font-bold tracking-widest pt-10">SYSTEM READY</div>
                </div>
                <div class="flex gap-4">
                    <input id="conCat" placeholder="ID..." class="w-1/3 bg-slate-900 border-none p-6 rounded-2xl text-xs font-black uppercase text-blue-400 shadow-inner">
                    <input id="conQ" placeholder="Вопрос..." class="flex-grow bg-slate-900 border-none p-6 rounded-2xl text-sm text-white shadow-inner font-medium">
                    <button onclick="consoleAsk()" class="bg-purple-600 w-20 rounded-2xl hover:bg-purple-500 flex items-center justify-center transition-all shadow-lg"><i class="fas fa-paper-plane text-2xl"></i></button>
                </div>
            </section>
        </div>
    </div>

    <!-- MODALS -->
    
    <div id="mSet" class="modal">
        <div class="bg-slate-900 p-12 rounded-[3rem] w-[600px] border border-slate-700 relative shadow-2xl">
            <h3 class="text-2xl font-black mb-8 tracking-widest text-white">CONFIG: <span id="mSetId" class="text-yellow-500"></span></h3>
            <textarea id="setGreet" rows="3" class="w-full bg-slate-800 p-6 rounded-2xl mb-6 text-sm outline-none focus:ring-2 ring-yellow-500 text-white shadow-inner" placeholder="Приветствие..."></textarea>
            <textarea id="setPrompt" rows="8" class="w-full bg-slate-800 p-6 rounded-2xl mb-8 text-sm outline-none focus:ring-2 ring-yellow-500 text-white shadow-inner" placeholder="Системный промпт..."></textarea>
            <button onclick="saveSet()" class="w-full bg-yellow-600 py-5 rounded-2xl font-black text-slate-900 hover:bg-yellow-500 uppercase tracking-widest shadow-xl">СОХРАНИТЬ</button>
            <button onclick="document.getElementById('mSet').classList.remove('flex-modal')" class="absolute top-8 right-8 text-slate-500 hover:text-white"><i class="fas fa-times text-2xl"></i></button>
        </div>
    </div>

    <div id="mWid" class="modal">
        <div class="bg-slate-900 p-12 rounded-[3rem] w-[800px] border border-slate-700 relative shadow-2xl">
            <h3 class="text-2xl font-black mb-8 tracking-widest text-green-500 uppercase">КОД ВСТАВКИ</h3>
            <div class="space-y-8">
                <div>
                    <p class="text-xs font-black text-slate-500 mb-3 uppercase tracking-widest">JS WIDGET (Сайты / Лендинги)</p>
                    <div id="codeJS" class="bg-black/50 p-6 rounded-2xl text-[11px] font-mono text-green-400 break-all select-all border border-slate-800 shadow-inner"></div>
                </div>
                <div>
                    <p class="text-xs font-black text-slate-500 mb-3 uppercase tracking-widest">IFRAME (Telegram Mini App)</p>
                    <div id="codeFrame" class="bg-black/50 p-6 rounded-2xl text-[11px] font-mono text-blue-400 break-all select-all border border-slate-800 shadow-inner"></div>
                </div>
            </div>
            <button onclick="document.getElementById('mWid').classList.remove('flex-modal')" class="absolute top-8 right-8 text-slate-500 hover:text-white"><i class="fas fa-times text-2xl"></i></button>
        </div>
    </div>

    <div id="mFil" class="modal">
        <div class="bg-slate-900 w-[90%] h-[90%] rounded-[4rem] border border-slate-700 flex flex-col relative shadow-2xl overflow-hidden">
            <div class="p-12 border-b border-slate-700 flex justify-between items-center bg-slate-900 z-10">
                <h3 class="text-3xl font-black uppercase tracking-widest text-white">ФАЙЛЫ: <span id="mFilId" class="text-blue-500"></span></h3>
                <button onclick="document.getElementById('mFil').classList.remove('flex-modal')" class="text-slate-500 hover:text-white"><i class="fas fa-times text-3xl"></i></button>
            </div>
            <div id="mFilContent" class="flex-grow overflow-y-auto p-12 grid grid-cols-1 md:grid-cols-2 gap-8 custom-scroll bg-slate-950/50"></div>
        </div>
    </div>

    <script>
        let cur = '';
        function openModal(id) { document.getElementById(id).classList.add('flex-modal'); }
        function closeModal(id) { document.getElementById(id).classList.remove('flex-modal'); }

        // SETTINGS
        function openSet(cat) {
            cur = cat; document.getElementById('mSetId').innerText = cat;
            document.getElementById('setGreet').value = 'Loading...';
            openModal('mSet');
            fetch('index.php', { method: 'POST', body: new URLSearchParams({action:'get_settings', category:cat}) })
                .then(r => r.json()).then(d => {
                    document.getElementById('setGreet').value = d.greeting || '';
                    document.getElementById('setPrompt').value = d.prompt || '';
                });
        }
        function saveSet() {
            const fd = new FormData();
            fd.append('action', 'save_settings'); fd.append('category', cur);
            fd.append('greeting', document.getElementById('setGreet').value);
            fd.append('prompt', document.getElementById('setPrompt').value);
            fetch('index.php', { method: 'POST', body: fd }).then(() => { alert('Saved'); closeModal('mSet'); });
        }

        // WIDGET
        function openWid(cat) {
            const url = "<?php echo $BASE_URL; ?>?view=chat&cat=" + cat;
            document.getElementById('codeFrame').innerText = `<iframe src="${url}" width="100%" height="100%" frameborder="0" allow="clipboard-read; clipboard-write"></iframe>`;
            
            document.getElementById('codeJS').innerText = `<script>(function(){var b=document.createElement('div'),w=document.createElement('div'),i=document.createElement('iframe');b.innerHTML='<i class="fas fa-robot"></i>';b.style="position:fixed;bottom:30px;right:30px;width:70px;height:70px;background:#2563eb;color:#fff;border-radius:50%;display:flex;align-items:center;justify-content:center;cursor:pointer;z-index:2147483647;box-shadow:0 15px 40px rgba(0,0,0,0.4);font-size:30px;transition:0.3s;";w.style="position:fixed;bottom:100px;right:20px;width:min(400px,94vw);height:min(600px,80vh);z-index:2147483647;display:none;border-radius:20px;overflow:hidden;box-shadow:0 30px 90px rgba(0,0,0,0.8);border:1px solid rgba(255,255,255,0.1);background:#0f172a;";if(window.innerWidth<600){w.style.right="3vw";w.style.bottom="110px";}i.src="${url}";i.style="width:100%;height:100%;border:none;";i.setAttribute('allow', 'clipboard-read; clipboard-write');w.appendChild(i);document.body.appendChild(b);document.body.appendChild(w);b.onclick=function(){var s=w.style.display==='none';w.style.display=s?'block':'none';if(s)i.src=i.src;};})();<\/script><link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">`;
            openModal('mWid');
        }

        // FILES
        function openFil(cat) {
            cur = cat; document.getElementById('mFilId').innerText = cat;
            document.getElementById('mFilContent').innerHTML = '<div class="col-span-2 text-center text-slate-500 py-20 uppercase font-black tracking-widest">LOADING...</div>';
            openModal('mFil');
            
            const fd = new FormData(); fd.append('action', 'get_files_list'); fd.append('category', cat);
            fetch('index.php', { method: 'POST', body: fd }).then(r => r.json()).then(files => {
                if(!files.length) { document.getElementById('mFilContent').innerHTML = '<div class="col-span-2 text-center text-slate-500 py-20 uppercase font-black tracking-widest">EMPTY BASE</div>'; return; }
                document.getElementById('mFilContent').innerHTML = files.map(f => `
                    <div class="bg-slate-800 p-8 rounded-[2rem] flex justify-between items-center shadow-lg border border-slate-700/50 hover:border-blue-500 transition-all">
                        <div>
                            <div class="font-black text-lg text-white mb-1 truncate w-48">${f.source}</div>
                            <div class="text-xs text-slate-500 font-bold uppercase tracking-widest">${f.chunks} SEGMENTS</div>
                        </div>
                        <div class="flex gap-3">
                             <button onclick="viewC('${cat}','${f.source.replace(/'/g, "\\'")}')" class="w-12 h-12 rounded-xl bg-slate-700 text-blue-400 hover:bg-blue-600 hover:text-white flex items-center justify-center transition-all"><i class="fas fa-eye text-lg"></i></button>
                             <button onclick="delF('${cat}','${f.source.replace(/'/g, "\\'")}')" class="w-12 h-12 rounded-xl bg-slate-700 text-red-400 hover:bg-red-600 hover:text-white flex items-center justify-center transition-all"><i class="fas fa-trash text-lg"></i></button>
                        </div>
                    </div>`).join('');
            });
        }

        function viewC(cat, src) {
            const fd = new FormData(); fd.append('action', 'get_file_content'); fd.append('category', cat); fd.append('source', src);
            fetch('index.php', { method: 'POST', body: fd }).then(r => r.json()).then(chunks => {
                document.getElementById('mFilContent').innerHTML = `<button onclick="openFil('${cat}')" class="col-span-2 mb-6 bg-slate-800 p-5 rounded-2xl text-xs font-black hover:bg-slate-700 transition-all uppercase tracking-widest shadow-lg text-white w-full">← BACK TO FILES</button>` + 
                chunks.map((c, i) => `
                    <div class="bg-slate-800/80 p-8 rounded-[2.5rem] border border-slate-700/50 text-sm text-slate-300 leading-relaxed relative group">
                         <div class="text-[10px] font-black text-blue-500 mb-4 uppercase tracking-widest flex justify-between">
                            <span>CHUNK #${i+1}</span>
                            <span class="text-slate-600">${c.created_at}</span>
                         </div>
                         <div class="text-sm text-slate-300 leading-loose font-light whitespace-pre-wrap">${c.content}</div>
                    </div>`).join('');
            });
        }

        function delF(cat, src) { if(confirm('Удалить файл?')) { const fd = new FormData(); fd.append('action', 'delete_file'); fd.append('category', cat); fd.append('source', src); fetch('index.php', { method: 'POST', body: fd }).then(() => openFil(cat)); } }
        function wipeCat(cat) { if(confirm('ОЧИСТИТЬ ВСЮ КАТЕГОРИЮ?')) { const fd = new FormData(); fd.append('action', 'clear_category'); fd.append('category', cat); fetch('index.php', { method: 'POST', body: fd }).then(() => location.reload()); } }

        // TEST CHAT
        function consoleAsk() {
            const q = document.getElementById('conQ').value;
            const c = document.getElementById('conCat').value;
            if(!q || !c) return alert('Input Data');
            const box = document.getElementById('conOut');
            box.innerHTML += `<div class="text-right mb-6"><span class="bg-blue-600 px-6 py-3 rounded-[1.5rem] rounded-tr-none text-sm font-bold shadow-lg text-white inline-block">${q}</span></div>`;
            
            const fd = new FormData(); fd.append('action', 'ask'); fd.append('question', q); fd.append('category', c);
            fetch('index.php', { method: 'POST', body: fd }).then(r => r.json()).then(d => {
                if(d.error_api) box.innerHTML += `<div class="text-left mb-6"><div class="bg-slate-800/80 text-slate-300 p-6 rounded-[2rem] rounded-tl-none text-xs border border-red-500/30"><b>[РЕЖИМ ДИАГНОСТИКИ]</b><br>Баланс пуст. Контекст:<br><hr class="border-white/10 my-2">${d.debug_context.replace(/\n/g, '<br>')}</div></div>`;
                else box.innerHTML += `<div class="text-left mb-6"><div class="bg-slate-800 text-white p-6 rounded-[2rem] rounded-tl-none text-sm shadow-md leading-relaxed">${d.choices[0].message.content.replace(/\n/g, '<br>')}</div></div>`;
                box.scrollTop = box.scrollHeight;
            });
        }

        document.getElementById('formImp').onsubmit = function(e) {
            e.preventDefault();
            const btn = this.querySelector('button'); 
            const oldText = btn.innerText;
            btn.innerText = "ЗАГРУЗКА..."; btn.disabled = true;
            
            fetch('index.php', { method: 'POST', body: new FormData(this) })
                .then(r => r.json())
                .then(d => { alert(d.message); location.reload(); })
                .catch(e => { alert('Ошибка загрузки. Проверьте размер файлов.'); btn.innerText = oldText; btn.disabled = false; });
        }
    </script>
</body>
</html>