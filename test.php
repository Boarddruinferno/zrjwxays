<?php
/**
 * =========================================================================
 * AI HUB MLM PRO - ПОЛНЫЙ СЕРВИС С ВСЕМИ ФУНКЦИЯМИ
 * =========================================================================
 * Поддерживает: PDF, TXT, DOC, DOCX, PPT, PPTX
 * Виджеты: JS (плавающая кнопка) + iFrame
 * =========================================================================
 */

// 1. ЯДРО
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);

// Отключаем кэширование
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

// 2. КОНФИГ
$admin_login = 'admin';
$admin_pass = 'sA3rM3fI0f';
$db_config = ['host'=>'localhost', 'user'=>'airag', 'pass'=>'sA3rM3fI0f', 'name'=>'airag'];
$deepseek_key = 'sk-e324aa032b524a4dbedb23f4269d1656';

$protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
$BASE_URL = $protocol . "://" . $_SERVER['HTTP_HOST'] . dirname($_SERVER['PHP_SELF']) . '/';

// 3. ПАРСЕРЫ ФАЙЛОВ
function parseTxt($file) {
    return file_get_contents($file);
}

function parsePdf($file) {
    $output = shell_exec("pdftotext -enc UTF-8 -layout " . escapeshellarg($file) . " -");
    return $output ?: file_get_contents($file);
}

function parseDocx($file) {
    $content = '';
    $zip = new ZipArchive;
    if ($zip->open($file) === TRUE) {
        if (($index = $zip->locateName('word/document.xml')) !== false) {
            $data = $zip->getFromIndex($index);
            $content = strip_tags(str_replace(['</w:p>', '<w:br/>', '</w:r>'], ["\n", "\n", " "], $data));
        }
        $zip->close();
    }
    return $content;
}

function parseDoc($file) {
    // Для старых .doc используем антиворд или конвертацию
    $output = shell_exec("antiword " . escapeshellarg($file) . " 2>/dev/null");
    if (!$output) {
        // Пытаемся конвертировать в txt
        $output = shell_exec("catdoc " . escapeshellarg($file) . " 2>/dev/null");
    }
    return $output ?: "Формат .doc требует установки catdoc или antiword на сервере";
}

function parsePptx($file) {
    $content = '';
    $zip = new ZipArchive;
    if ($zip->open($file) === TRUE) {
        // Ищем слайды в презентации
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $filename = $zip->getNameIndex($i);
            if (preg_match('/slide\d+\.xml/', $filename) || preg_match('/ppt\/slides\/slide\d+\.xml/', $filename)) {
                $data = $zip->getFromIndex($i);
                $content .= strip_tags(str_replace(['</a:t>', '</a:p>'], [" ", "\n"], $data)) . "\n";
            }
        }
        $zip->close();
    }
    return $content;
}

function parsePpt($file) {
    // Для старых .ppt используем конвертацию
    $output = shell_exec("pptx2txt " . escapeshellarg($file) . " 2>/dev/null");
    if (!$output) {
        return "Формат .ppt требует установки pptx2txt на сервере. Загрузите файл в формате PPTX.";
    }
    return $output;
}

function cleanText($text) {
    $text = mb_convert_encoding($text, 'UTF-8', 'auto');
    return trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text));
}

// 4. БАЗА ДАННЫХ
$db = new mysqli($db_config['host'], $db_config['user'], $db_config['pass'], $db_config['name']);
if ($db->connect_error) die("DB Error: " . $db->connect_error);
$db->set_charset("utf8mb4");

// Создаем таблицы
$db->query("CREATE TABLE IF NOT EXISTS `ai_knowledge_base` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category` VARCHAR(50),
    `content` LONGTEXT,
    `source` VARCHAR(255),
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FULLTEXT KEY `content_search` (`content`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

$db->query("CREATE TABLE IF NOT EXISTS `ai_category_settings` (
    `category` VARCHAR(50) PRIMARY KEY,
    `company_name` VARCHAR(100) DEFAULT '',
    `widget_title` VARCHAR(100) DEFAULT '',
    `greeting` TEXT,
    `system_prompt` TEXT,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

$db->query("CREATE TABLE IF NOT EXISTS `token_usage` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `category` VARCHAR(50),
    `request_type` VARCHAR(20),
    `input_tokens` INT,
    `output_tokens` INT,
    `estimated_cost` DECIMAL(10,6),
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");

// 5. УТИЛИТЫ
function safeJsonExit($data) {
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function normalizeCategory($cat) {
    if (!$cat) return 'default';
    return preg_replace('/[^a-z0-9_]/', '', strtolower(trim($cat)));
}

// 6. ВИДЖЕТ ЧАТА
if (isset($_GET['view']) && $_GET['view'] === 'chat') {
    $cat = normalizeCategory($_GET['cat'] ?? 'default');
    
    // Настройки категории
    $greeting = "Здравствуйте! Я ваш ИИ-помощник. Готов помочь!";
    $company_name = "AI Assistant";
    $widget_title = "AI Assistant";
    
    $res = $db->query("SELECT greeting, company_name, widget_title FROM ai_category_settings WHERE category = '$cat'");
    if ($res && $row = $res->fetch_assoc()) {
        if (!empty($row['greeting'])) $greeting = $row['greeting'];
        if (!empty($row['company_name'])) $company_name = $row['company_name'];
        if (!empty($row['widget_title'])) $widget_title = $row['widget_title'];
    }
    ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo htmlspecialchars($widget_title); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background: #0f172a; color: white; margin: 0; font-family: sans-serif; height: 100vh; }
        .chat-container { display: flex; flex-direction: column; height: 100%; }
        .messages { flex: 1; overflow-y: auto; padding: 16px; display: flex; flex-direction: column; gap: 12px; }
        .msg { max-width: 85%; padding: 12px 16px; border-radius: 18px; line-height: 1.5; word-wrap: break-word; }
        .msg-ai { background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); border: 1px solid #334155; align-self: flex-start; }
        .msg-user { background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%); color: white; align-self: flex-end; }
        .typing-dot { width: 8px; height: 8px; background: #64748b; border-radius: 50%; margin: 0 3px; animation: typing 1.4s infinite; }
        .typing-dot:nth-child(2) { animation-delay: 0.2s; }
        .typing-dot:nth-child(3) { animation-delay: 0.4s; }
        @keyframes typing { 0%, 60%, 100% { transform: translateY(0); } 30% { transform: translateY(-6px); } }
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-thumb { background: #475569; border-radius: 10px; }
    </style>
</head>
<body>
    <div class="chat-container">
        <header class="p-4 bg-gradient-to-r from-slate-900 to-slate-800 border-b border-white/10 flex justify-between items-center shadow-lg">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-gradient-to-br from-blue-600 to-cyan-500 rounded-full flex items-center justify-center text-white shadow-lg">
                    <i class="fas fa-robot"></i>
                </div>
                <div>
                    <div class="font-bold text-white"><?php echo htmlspecialchars($widget_title); ?></div>
                    <div class="text-xs text-green-400 flex items-center gap-1">
                        <span class="w-2 h-2 bg-green-400 rounded-full animate-pulse"></span> Online
                    </div>
                </div>
            </div>
            <button onclick="location.reload()" class="text-slate-400 hover:text-white p-2 rounded-full hover:bg-slate-800 transition-all">
                <i class="fas fa-sync-alt"></i>
            </button>
        </header>

        <div id="box" class="messages">
            <div class="msg msg-ai">
                <div class="flex items-center gap-2 mb-2">
                    <div class="w-6 h-6 bg-gradient-to-br from-blue-500 to-cyan-400 rounded-full flex items-center justify-center text-xs">
                        <i class="fas fa-robot"></i>
                    </div>
                    <span class="text-xs font-bold text-cyan-300"><?php echo htmlspecialchars($company_name); ?> AI</span>
                </div>
                <?php echo nl2br(htmlspecialchars($greeting)); ?>
            </div>
        </div>

        <div class="p-4 bg-slate-900 border-t border-white/10">
            <div class="flex gap-2">
                <textarea id="q" rows="1" placeholder="Напишите вопрос..." 
                         class="flex-1 bg-slate-800 rounded-xl p-3 text-white resize-none outline-none placeholder-slate-500"
                         oninput="this.style.height='';this.style.height=this.scrollHeight+'px'"></textarea>
                <button onclick="send()" id="btn" class="w-12 h-12 bg-gradient-to-br from-blue-600 to-cyan-500 rounded-xl flex items-center justify-center text-white shadow-lg hover:opacity-90 transition-all">
                    <i class="fas fa-paper-plane"></i>
                </button>
            </div>
            <div class="text-xs text-slate-500 mt-2 text-center">
                Нажмите Enter для отправки, Shift+Enter для новой строки
            </div>
        </div>
    </div>

    <script>
        const cat = "<?php echo $cat; ?>";
        
        async function send() {
            const input = document.getElementById('q'), box = document.getElementById('box'), btn = document.getElementById('btn');
            if(!input.value.trim()) return;
            
            const question = input.value;
            input.value = '';
            input.style.height = '44px';
            
            box.innerHTML += `<div class="msg msg-user">${question.replace(/\n/g, '<br>')}</div>`;
            box.scrollTop = box.scrollHeight;
            
            btn.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i>';
            btn.disabled = true;
            
            const loadingId = 'loading-' + Date.now();
            box.innerHTML += `<div id="${loadingId}" class="msg msg-ai">
                <div class="flex items-center gap-2">
                    <div class="typing-dot"></div><div class="typing-dot"></div><div class="typing-dot"></div>
                </div>
            </div>`;
            box.scrollTop = box.scrollHeight;
            
            try {
                const formData = new FormData();
                formData.append('action', 'ask');
                formData.append('question', question);
                formData.append('category', cat);
                
                const response = await fetch('index.php', { method: 'POST', body: formData });
                const data = await response.json();
                
                document.getElementById(loadingId).remove();
                
                if(data.error) {
                    box.innerHTML += `<div class="msg msg-ai text-red-300 border border-red-600/30">Ошибка: ${data.message}</div>`;
                } else {
                    const answer = data.choices[0].message.content;
                    box.innerHTML += `<div class="msg msg-ai">
                        <div class="flex items-center gap-2 mb-2">
                            <div class="w-6 h-6 bg-gradient-to-br from-blue-500 to-cyan-400 rounded-full flex items-center justify-center text-xs">
                                <i class="fas fa-robot"></i>
                            </div>
                            <span class="text-xs font-bold text-cyan-300"><?php echo htmlspecialchars($company_name); ?> AI</span>
                        </div>
                        ${answer.replace(/\n/g, '<br>')}
                    </div>`;
                }
            } catch(error) {
                document.getElementById(loadingId)?.remove();
                box.innerHTML += `<div class="msg msg-ai text-red-300 border border-red-600/30">Ошибка сети: ${error.message}</div>`;
            }
            
            btn.innerHTML = '<i class="fas fa-paper-plane"></i>';
            btn.disabled = false;
            box.scrollTop = box.scrollHeight;
        }
        
        document.getElementById('q').addEventListener('keypress', function(e) {
            if(e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                send();
            }
        });
        
        // Telegram Web App
        if(typeof Telegram !== 'undefined' && Telegram.WebApp) {
            Telegram.WebApp.ready();
            Telegram.WebApp.expand();
            Telegram.WebApp.setHeaderColor('#0f172a');
        }
    </script>
</body>
</html>
    <?php
    exit;
}

// 7. API BACKEND
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    
    // ASK AI
    if ($action === 'ask') {
        $question = trim($_POST['question']);
        $category = normalizeCategory($_POST['category'] ?? 'default');
        
        // Получаем промпт категории
        $system_prompt = "";
        $company_name = "";
        $res = $db->query("SELECT system_prompt, company_name FROM ai_category_settings WHERE category = '$category'");
        if ($res && $row = $res->fetch_assoc()) {
            if (!empty($row['system_prompt'])) $system_prompt = $row['system_prompt'];
            if (!empty($row['company_name'])) $company_name = $row['company_name'];
        }
        
        if (empty($system_prompt)) {
            $system_prompt = "Ты полезный ИИ-помощник компании " . ($company_name ?: $category) . ". Отвечай на вопросы по продукции и бизнесу. Будь дружелюбным и мотивирующим!";
        }
        
        // Ищем в базе знаний
        $context = "";
        $search_query = $db->real_escape_string($question);
        $res = $db->query("SELECT content FROM ai_knowledge_base WHERE category = '$category' ORDER BY id DESC LIMIT 5");
        if ($res && $res->num_rows > 0) {
            while($row = $res->fetch_assoc()) {
                $context .= cleanText($row['content']) . "\n\n";
            }
        }
        
        // Формируем системное сообщение с промптом
        $system_message = $system_prompt . "\n\n";

        // Добавляем инструкции
        $system_message .= "ВАЖНЫЕ ИНСТРУКЦИИ:\n";
        $system_message .= "1. Отвечай ТОЛЬКО на основе контекста ниже\n";
        $system_message .= "2. Если информации нет в контексте - скажи об этом\n";
        $system_message .= "3. НИКОГДА не упоминай, что ты ИИ-ассистент, AI, нейросеть, DeepSeek или любой другой искусственный интеллект\n";
        $system_message .= "4. Представляйся как помощник и эксперт компании " . ($company_name ?: $category) . "\n";
        $system_message .= "5. Будь дружелюбным, но профессиональным\n";
        $system_message .= "6. Всегда связывай ответ с продукцией компании из контекста ниже\n";
        $system_message .= "7. Если вопрос связан с темой похудения, здоровья, энергии - обязательно упомяни продукцию компании (Full Energy, коктейли и т.д.)\n";
        $system_message .= "8. Завершай ответ: 'Для персонализированной помощи напишите вашему наставнику! 🚀'\n\n";

        // Добавляем контекст если есть
        if ($context) {
            $system_message .= "КОНТЕКСТ ИЗ БАЗЫ ЗНАНИЙ (ПРОДУКЦИЯ КОМПАНИИ):\n" . $context . "\n";
            $system_message .= "ОТВЕЧАЙ ТОЛЬКО НА ОСНОВЕ ЭТОГО КОНТЕКСТА И ВСЕГДА ССЫЛАЙСЯ НА ПРОДУКЦИЮ КОМПАНИИ!\n\n";
        } else {
            $system_message .= "В базе знаний нет информации по этому вопросу.\n";
            $system_message .= "Ответь, что информация отсутствует и предложи обратиться к наставнику.\n\n";
        }
        
        // Отправляем в DeepSeek с правильной структурой
        $ch = curl_init('https://api.deepseek.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $deepseek_key
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => 'deepseek-chat',
                'messages' => [
                    ['role' => 'system', 'content' => $system_message],
                    ['role' => 'user', 'content' => $question]
                ],
                'temperature' => 0.7,
                'max_tokens' => 1500,
                'presence_penalty' => 0.1,
                'frequency_penalty' => 0.1
            ]),
            CURLOPT_TIMEOUT => 30
        ]);
        
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($http_code === 200) {
            $result = json_decode($response, true);
            
            // Проверяем ответ на запрещенные фразы
            $answer = $result['choices'][0]['message']['content'] ?? '';
            $forbidden_phrases = [
                'я ИИ', 'я искусственный интеллект', 'я ассистент', 'я нейросеть',
                'DeepSeek', 'AI ассистент', 'виртуальный помощник', 'чат-бот',
                'я чат-бот', 'как языковая модель', 'я языковая модель',
                'как AI модель', 'AI помощник', 'искусственный интеллект помощник'
            ];
            
            $contains_forbidden = false;
            foreach ($forbidden_phrases as $phrase) {
                if (stripos($answer, $phrase) !== false) {
                    $contains_forbidden = true;
                    break;
                }
            }
            
            // Если есть запрещенные фразы, делаем перегенерацию
            if ($contains_forbidden) {
                // Добавляем дополнительные инструкции
                $system_message .= "\nВАЖНО: НЕ УПОМИНАЙ СЛОВА 'ИИ', 'AI', 'нейросеть', 'ассистент', 'DeepSeek', 'чат-бот'. Ты эксперт компании!\n";
                
                $ch2 = curl_init('https://api.deepseek.com/v1/chat/completions');
                curl_setopt_array($ch2, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_HTTPHEADER => [
                        'Content-Type: application/json',
                        'Authorization: Bearer ' . $deepseek_key
                    ],
                    CURLOPT_POSTFIELDS => json_encode([
                        'model' => 'deepseek-chat',
                        'messages' => [
                            ['role' => 'system', 'content' => $system_message],
                            ['role' => 'user', 'content' => $question]
                        ],
                        'temperature' => 0.3,
                        'max_tokens' => 1500,
                        'presence_penalty' => 0.3,
                        'frequency_penalty' => 0.3
                    ]),
                    CURLOPT_TIMEOUT => 30
                ]);
                
                $response2 = curl_exec($ch2);
                $http_code2 = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                curl_close($ch2);
                
                if ($http_code2 === 200) {
                    $result = json_decode($response2, true);
                    $answer = $result['choices'][0]['message']['content'] ?? $answer;
                }
            }
            
            // Логируем использование
            $input_tokens = $result['usage']['prompt_tokens'] ?? 0;
            $output_tokens = $result['usage']['completion_tokens'] ?? 0;
            $estimated_cost = ($input_tokens * 0.14 + $output_tokens * 0.28) / 1000000;
            
            $db->query("INSERT INTO token_usage (category, request_type, input_tokens, output_tokens, estimated_cost) 
                       VALUES ('$category', 'ask', $input_tokens, $output_tokens, $estimated_cost)");
            
            safeJsonExit($result);
        } else {
            safeJsonExit([
                'choices' => [[
                    'message' => [
                        'content' => $context ? "На основе информации из базы: " . mb_substr($context, 0, 500) . "...\n\nДля подробной помощи обратитесь к вашему наставнику! 🚀" 
                                   : "Информация по этому вопросу отсутствует в базе. Обратитесь к вашему наставнику за помощью! 🚀"
                    ]
                ]]
            ]);
        }
    }
    
    // IMPORT
    if ($action === 'import') {
        $category = $db->real_escape_string($_POST['category'] ?? 'default');
        $count = 0;
        
        if (!empty($_FILES['files']['name'][0])) {
            foreach ($_FILES['files']['tmp_name'] as $k => $tmp) {
                if ($_FILES['files']['error'][$k] !== 0) continue;
                
                $name = $_FILES['files']['name'][$k];
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $src = $db->real_escape_string($name);
                $content = "";
                
                // Обработка разных форматов
                switch ($ext) {
                    case 'txt':
                        $content = parseTxt($tmp);
                        break;
                    case 'pdf':
                        $content = parsePdf($tmp);
                        break;
                    case 'docx':
                        $content = parseDocx($tmp);
                        break;
                    case 'doc':
                        $content = parseDoc($tmp);
                        break;
                    case 'pptx':
                        $content = parsePptx($tmp);
                        break;
                    case 'ppt':
                        $content = parsePpt($tmp);
                        break;
                    default:
                        $content = "Формат .$ext не поддерживается для парсинга.";
                }
                
                $content = cleanText($content);
                if (strlen($content) > 10) {
                    // Разбиваем на чанки
                    $chunk_size = 2000;
                    $len = strlen($content);
                    for ($i = 0; $i < $len; $i += $chunk_size) {
                        $chunk = $db->real_escape_string(substr($content, $i, $chunk_size));
                        $db->query("INSERT INTO ai_knowledge_base (category, content, source) VALUES ('$category', '$chunk', '$src')");
                        $count++;
                    }
                }
            }
        }
        
        safeJsonExit(['status' => 'success', 'message' => "Импортировано $count фрагментов из " . count($_FILES['files']['name']) . " файлов"]);
    }
    
    // SETTINGS
    if ($action === 'get_settings') {
        $category = $db->real_escape_string($_POST['category'] ?? '');
        $res = $db->query("SELECT * FROM ai_category_settings WHERE category = '$category'");
        if ($res && $row = $res->fetch_assoc()) {
            safeJsonExit($row);
        } else {
            safeJsonExit(['category' => $category, 'company_name' => '', 'widget_title' => '', 'greeting' => '', 'system_prompt' => '']);
        }
    }
    
    if ($action === 'save_settings') {
        $category = $db->real_escape_string($_POST['category'] ?? '');
        $company_name = $db->real_escape_string($_POST['company_name'] ?? '');
        $widget_title = $db->real_escape_string($_POST['widget_title'] ?? '');
        $greeting = $db->real_escape_string($_POST['greeting'] ?? '');
        $system_prompt = $db->real_escape_string($_POST['system_prompt'] ?? '');
        
        // Проверяем, существует ли уже запись
        $res = $db->query("SELECT * FROM ai_category_settings WHERE category = '$category'");
        if ($res && $res->num_rows > 0) {
            // Обновляем существующую запись
            $db->query("UPDATE ai_category_settings SET 
                company_name = '$company_name',
                widget_title = '$widget_title',
                greeting = '$greeting',
                system_prompt = '$system_prompt'
                WHERE category = '$category'");
        } else {
            // Вставляем новую запись
            $db->query("INSERT INTO ai_category_settings (category, company_name, widget_title, greeting, system_prompt) 
                       VALUES ('$category', '$company_name', '$widget_title', '$greeting', '$system_prompt')");
        }
        
        safeJsonExit(['status' => 'success', 'message' => 'Настройки сохранены']);
    }
    
    // GET FILES
    if ($action === 'get_files_list') {
        $category = $db->real_escape_string($_POST['category'] ?? '');
        $files = [];
        $res = $db->query("SELECT source, COUNT(*) as chunks, MAX(created_at) as last_updated 
                          FROM ai_knowledge_base WHERE category = '$category' GROUP BY source ORDER BY last_updated DESC");
        while ($row = $res->fetch_assoc()) {
            $files[] = $row;
        }
        safeJsonExit($files);
    }
    
    // DELETE FILE
    if ($action === 'delete_file') {
        $category = $db->real_escape_string($_POST['category'] ?? '');
        $source = $db->real_escape_string($_POST['source'] ?? '');
        $db->query("DELETE FROM ai_knowledge_base WHERE category = '$category' AND source = '$source'");
        safeJsonExit(['status' => 'success', 'message' => 'Файл удален']);
    }
    
    // CLEAR CATEGORY
    if ($action === 'clear_category') {
        $category = $db->real_escape_string($_POST['category'] ?? '');
        $db->query("DELETE FROM ai_knowledge_base WHERE category = '$category'");
        $db->query("DELETE FROM ai_category_settings WHERE category = '$category'");
        safeJsonExit(['status' => 'success', 'message' => 'Категория очищена']);
    }
    
    // STATISTICS
    if ($action === 'get_stats') {
        $stats = [];
        
        // Общая статистика
        $res = $db->query("SELECT COUNT(DISTINCT category) as cats, COUNT(*) as chunks FROM ai_knowledge_base");
        $stats['general'] = $res->fetch_assoc();
        
        // Использование токенов
        $res = $db->query("SELECT DATE(created_at) as date, SUM(estimated_cost) as cost FROM token_usage GROUP BY DATE(created_at) ORDER BY date DESC LIMIT 7");
        $stats['usage'] = [];
        while ($row = $res->fetch_assoc()) {
            $stats['usage'][] = $row;
        }
        
        // По категориям
        $res = $db->query("SELECT category, SUM(estimated_cost) as cost FROM token_usage GROUP BY category ORDER BY cost DESC");
        $stats['by_category'] = [];
        while ($row = $res->fetch_assoc()) {
            $stats['by_category'][] = $row;
        }
        
        safeJsonExit($stats);
    }
}

// 8. ЛОГИН
if (isset($_POST['login_action'])) {
    if ($_POST['user'] === $admin_login && $_POST['pass'] === $admin_pass) {
        $_SESSION['auth'] = true;
        header("Location: index.php");
        exit;
    } else {
        $login_error = "Неверный логин или пароль";
    }
}

// 9. ЛОГАУТ
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: index.php");
    exit;
}

// 10. ПРОВЕРКА АВТОРИЗАЦИИ
if (!isset($_SESSION['auth']) || !$_SESSION['auth']): ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>AI Hub MLM Pro - Login</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gradient-to-br from-slate-950 to-slate-900 flex items-center justify-center min-h-screen text-white">
    <div class="bg-slate-900/70 backdrop-blur-xl p-12 rounded-[4rem] border border-slate-800 shadow-2xl w-full max-w-md">
        <div class="text-center mb-10">
            <div class="w-20 h-20 bg-gradient-to-br from-blue-600 to-cyan-500 rounded-2xl flex items-center justify-center mx-auto mb-6 shadow-lg">
                <i class="fas fa-robot text-3xl"></i>
            </div>
            <h1 class="text-3xl font-black bg-gradient-to-r from-blue-400 to-cyan-300 bg-clip-text text-transparent">AI HUB MLM PRO</h1>
            <p class="text-slate-500 text-sm mt-2 font-bold tracking-widest">ADMIN PANEL</p>
        </div>
        
        <?php if(isset($login_error)): ?>
            <div class="bg-red-900/30 border border-red-700 rounded-2xl p-4 mb-6 text-red-300 text-sm">
                <i class="fas fa-exclamation-circle mr-2"></i><?php echo $login_error; ?>
            </div>
        <?php endif; ?>
        
        <form method="POST" class="space-y-6">
            <input type="hidden" name="login_action" value="1">
            
            <div class="relative">
                <div class="absolute left-4 top-1/2 transform -translate-y-1/2 text-slate-500">
                    <i class="fas fa-user"></i>
                </div>
                <input name="user" placeholder="Логин" required 
                       class="w-full bg-slate-800 border-none pl-12 pr-4 py-5 rounded-2xl text-white placeholder-slate-500 focus:ring-2 focus:ring-blue-500 outline-none shadow-inner">
            </div>
            
            <div class="relative">
                <div class="absolute left-4 top-1/2 transform -translate-y-1/2 text-slate-500">
                    <i class="fas fa-lock"></i>
                </div>
                <input type="password" name="pass" placeholder="Пароль" required 
                       class="w-full bg-slate-800 border-none pl-12 pr-4 py-5 rounded-2xl text-white placeholder-slate-500 focus:ring-2 focus:ring-blue-500 outline-none shadow-inner">
            </div>
            
            <button type="submit" 
                    class="w-full bg-gradient-to-r from-blue-600 to-cyan-500 py-5 rounded-2xl font-black text-white hover:opacity-90 transition-all shadow-lg tracking-widest uppercase">
                ВОЙТИ В АДМИНКУ
            </button>
        </form>
    </div>
</body>
</html>
<?php exit; endif; ?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>AI Hub MLM Pro - Admin</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body { background: #0f172a; color: white; font-family: sans-serif; }
        .glass { background: rgba(30,41,59,0.7); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,0.05); }
        .modal { display: none; position: fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.95); z-index:9999; align-items:center; justify-content:center; padding:20px; }
        .flex-modal { display: flex !important; }
        .btn-act { width: 44px; height: 44px; display: flex; align-items: center; justify-content: center; background: rgba(255,255,255,0.08); border-radius: 12px; cursor: pointer; transition: all 0.2s; }
        .btn-act:hover { background: rgba(255,255,255,0.15); transform: scale(1.08); }
        .scrollbar-thin::-webkit-scrollbar { width: 6px; } 
        .scrollbar-thin::-webkit-scrollbar-thumb { background: #475569; border-radius: 10px; }
    </style>
</head>
<body class="p-6">

<div class="max-w-7xl mx-auto">
    <!-- HEADER -->
    <header class="flex flex-col md:flex-row justify-between items-start md:items-center gap-6 mb-12">
        <div>
            <h1 class="text-5xl md:text-6xl font-black tracking-tighter text-transparent bg-clip-text bg-gradient-to-r from-blue-400 to-cyan-300">AI HUB MLM PRO</h1>
            <p class="text-xs text-slate-500 tracking-[0.5em] font-bold mt-2 uppercase">Multi-Functional Assistant</p>
        </div>
        <div class="flex flex-col md:flex-row gap-4">
            <button onclick="openStats()" class="bg-gradient-to-r from-purple-600 to-pink-500 px-6 py-3 rounded-2xl font-bold hover:opacity-90 transition-all shadow-lg text-sm uppercase tracking-wider">
                <i class="fas fa-chart-line mr-2"></i>Статистика
            </button>
            <a href="?logout=1" class="bg-slate-800 px-6 py-3 rounded-2xl font-bold hover:bg-slate-700 transition-all text-sm uppercase tracking-wider text-center">
                <i class="fas fa-sign-out-alt mr-2"></i>Выход
            </a>
        </div>
    </header>

    <!-- КАТЕГОРИИ -->
    <div class="glass p-8 rounded-[3rem] mb-10 border border-slate-800/50">
        <h2 class="text-2xl font-black mb-8 text-white flex items-center gap-3">
            <i class="fas fa-layer-group text-blue-400"></i> КАТЕГОРИИ / КОМПАНИИ
        </h2>
        
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6" id="categoriesList">
            <?php
            $res = $db->query("
                SELECT 
                    s.category,
                    s.company_name,
                    (SELECT COUNT(*) FROM ai_knowledge_base k WHERE k.category = s.category) as files_count
                FROM ai_category_settings s
                ORDER BY s.company_name ASC, s.category ASC
            ");
            
            if ($res->num_rows > 0) {
                while($row = $res->fetch_assoc()): 
                    $cat_name = $row['category'];
                    $company = !empty($row['company_name']) ? $row['company_name'] : $cat_name;
                    $files_count = $row['files_count'];
            ?>
            <div class="bg-gradient-to-br from-slate-800 to-slate-900 p-6 rounded-[2rem] border border-slate-700/50 hover:border-blue-500/50 transition-all hover:-translate-y-1">
                <div class="flex justify-between items-start mb-4">
                    <div class="flex-1 min-w-0">
                        <h3 class="font-bold text-white text-lg truncate"><?php echo htmlspecialchars($company); ?></h3>
                        <div class="text-xs text-slate-400 font-mono mt-1">ID: <?php echo htmlspecialchars($cat_name); ?></div>
                    </div>
                    <div class="flex gap-1 ml-2">
                        <button onclick="openSettings('<?php echo $cat_name; ?>')" class="btn-act text-yellow-500" title="Настройки">
                            <i class="fas fa-cog"></i>
                        </button>
                        <button onclick="openWidget('<?php echo $cat_name; ?>')" class="btn-act text-green-500" title="Виджет">
                            <i class="fas fa-code"></i>
                        </button>
                        <button onclick="openFiles('<?php echo $cat_name; ?>')" class="btn-act text-blue-400" title="Файлы">
                            <i class="fas fa-folder"></i>
                        </button>
                    </div>
                </div>
                <div class="text-3xl font-black text-white mb-2"><?php echo $files_count; ?></div>
                <div class="text-xs text-slate-500 font-bold uppercase">фрагментов</div>
                <div class="flex justify-between items-center mt-4 pt-4 border-t border-white/10">
                    <button onclick="testChat('<?php echo $cat_name; ?>')" class="text-xs text-cyan-400 hover:text-cyan-300 font-bold">
                        <i class="fas fa-comment mr-1"></i>Тест-чат
                    </button>
                    <button onclick="deleteCategory('<?php echo $cat_name; ?>')" class="text-xs text-red-400 hover:text-red-300 font-bold">
                        <i class="fas fa-trash mr-1"></i>Удалить
                    </button>
                </div>
            </div>
            <?php endwhile; ?>
            <?php } else { ?>
            <div class="col-span-full text-center py-12">
                <i class="fas fa-inbox text-4xl text-slate-700 mb-4"></i>
                <div class="text-lg font-bold text-slate-500 mb-2">Нет созданных категорий</div>
                <div class="text-sm text-slate-600">Создайте первую категорию через форму ниже</div>
            </div>
            <?php } ?>
        </div>
        
        <!-- СОЗДАНИЕ КАТЕГОРИИ -->
        <div class="mt-10 pt-8 border-t border-white/10">
            <h3 class="text-xl font-black mb-6 text-white flex items-center gap-3">
                <i class="fas fa-plus-circle text-green-500"></i> СОЗДАТЬ КАТЕГОРИЮ
            </h3>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <input type="text" id="newCatId" placeholder="ID категории" class="bg-slate-800 border-none p-4 rounded-2xl text-white" maxlength="50">
                <input type="text" id="newCatName" placeholder="Название компании" class="bg-slate-800 border-none p-4 rounded-2xl text-white" maxlength="100">
                <button onclick="createCategory()" class="bg-gradient-to-r from-green-600 to-emerald-500 p-4 rounded-2xl font-bold hover:opacity-90 transition-all">
                    <i class="fas fa-plus mr-2"></i>Создать
                </button>
            </div>
            <div class="text-xs text-slate-500 mt-3 flex items-center gap-2">
                <i class="fas fa-info-circle"></i>
                ID категории должен содержать только латинские буквы, цифры и подчеркивания
            </div>
        </div>
    </div>

    <!-- ОСНОВНЫЕ ФУНКЦИИ -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 mb-16">
        <!-- ИМПОРТ -->
        <section class="glass p-8 rounded-[3rem]">
            <h2 class="text-2xl font-black mb-6 text-blue-400 flex items-center gap-3">
                <i class="fas fa-file-import"></i> ИМПОРТ ДАННЫХ
            </h2>
            <form id="importForm" class="space-y-6">
                <input type="hidden" name="action" value="import">
                
                <div>
                    <label class="text-xs font-bold text-slate-500 uppercase mb-2 block">Категория</label>
                    <select name="category" required class="w-full bg-slate-900 border-none p-4 rounded-2xl text-white">
                        <option value="">-- Выберите категорию --</option>
                        <?php
                        $res = $db->query("SELECT category, company_name FROM ai_category_settings ORDER BY company_name");
                        while($row = $res->fetch_assoc()) {
                            $display = !empty($row['company_name']) ? $row['company_name'] . ' (' . $row['category'] . ')' : $row['category'];
                            echo '<option value="'.htmlspecialchars($row['category']).'">'.htmlspecialchars($display).'</option>';
                        }
                        ?>
                    </select>
                </div>
                
                <div class="border-2 border-dashed border-slate-700 rounded-[2rem] p-8 text-center hover:border-blue-500 transition-colors cursor-pointer relative bg-slate-900/30">
                    <i class="fas fa-cloud-upload-alt text-4xl text-slate-600 mb-4"></i>
                    <input type="file" name="files[]" multiple accept=".txt,.pdf,.doc,.docx,.ppt,.pptx" class="absolute inset-0 w-full h-full opacity-0 cursor-pointer" id="fileInput">
                    <p class="text-sm font-bold text-slate-400">Перетащите файлы или кликните</p>
                    <p class="text-xs text-slate-600 mt-2">TXT, PDF, DOC, DOCX, PPT, PPTX (до 100 файлов)</p>
                    <div id="fileList" class="mt-4 text-sm text-slate-500"></div>
                </div>
                
                <button type="submit" class="w-full bg-gradient-to-r from-blue-600 to-cyan-500 py-4 rounded-2xl font-black hover:opacity-90 transition-all shadow-lg text-lg">
                    <i class="fas fa-bolt mr-2"></i>ЗАПУСТИТЬ ИМПОРТ
                </button>
            </form>
        </section>
        
        <!-- ТЕСТ-ЧАТ -->
        <section class="glass p-8 rounded-[3rem]">
            <h2 class="text-2xl font-black mb-6 text-purple-400 flex items-center gap-3">
                <i class="fas fa-terminal"></i>ТЕСТОВЫЙ ЧАТ
            </h2>
            <div id="chatOutput" class="h-72 overflow-y-auto mb-6 bg-slate-900/50 rounded-[2rem] p-6 text-sm space-y-4 scrollbar-thin border border-slate-800">
                <div class="text-center text-slate-600 text-xs uppercase font-bold tracking-widest py-8">
                    <i class="fas fa-robot text-2xl mb-3 block text-slate-700"></i>
                    Тестовая консоль готова
                </div>
            </div>
            <div class="flex gap-3">
                <select id="chatCategory" class="flex-1 bg-slate-900 border-none p-4 rounded-2xl text-sm text-white">
                    <option value="">Категория</option>
                    <?php
                    $res = $db->query("SELECT category, company_name FROM ai_category_settings ORDER BY company_name");
                    while($row = $res->fetch_assoc()) {
                        $display = !empty($row['company_name']) ? $row['company_name'] . ' (' . $row['category'] . ')' : $row['category'];
                        echo '<option value="'.htmlspecialchars($row['category']).'">'.htmlspecialchars($display).'</option>';
                    }
                    ?>
                </select>
                <input id="chatQuestion" placeholder="Вопрос для теста..." class="flex-2 bg-slate-900 border-none p-4 rounded-2xl text-sm text-white">
                <button onclick="testConsole()" class="bg-gradient-to-r from-purple-600 to-pink-500 w-14 rounded-2xl hover:opacity-90 flex items-center justify-center shadow-lg">
                    <i class="fas fa-paper-plane"></i>
                </button>
            </div>
        </section>
    </div>
</div>

<!-- МОДАЛЬНЫЕ ОКНА -->
<div id="modalSettings" class="modal">
    <div class="bg-gradient-to-br from-slate-900 to-slate-800 p-8 rounded-[3rem] w-full max-w-3xl border border-slate-700 relative shadow-2xl max-h-[90vh] overflow-y-auto scrollbar-thin">
        <button onclick="closeModal('modalSettings')" class="absolute top-6 right-6 text-slate-500 hover:text-white text-2xl">
            <i class="fas fa-times"></i>
        </button>
        <h3 class="text-2xl font-black mb-8 text-white">НАСТРОЙКИ: <span id="modalCatName" class="text-yellow-500"></span></h3>
        <div class="space-y-6">
            <div><input id="setCompany" placeholder="Название компании" class="w-full bg-slate-800 p-4 rounded-2xl text-white"></div>
            <div><input id="setWidgetTitle" placeholder="Заголовок виджета" class="w-full bg-slate-800 p-4 rounded-2xl text-white"></div>
            <div><textarea id="setGreeting" rows="3" placeholder="Приветствие" class="w-full bg-slate-800 p-4 rounded-2xl text-white resize-none"></textarea></div>
            <div><textarea id="setPrompt" rows="8" placeholder="Системный промпт" class="w-full bg-slate-800 p-4 rounded-2xl text-white resize-none"></textarea></div>
            <button onclick="saveSettings()" class="w-full bg-gradient-to-r from-yellow-600 to-orange-500 py-4 rounded-2xl font-black hover:opacity-90 transition-all shadow-lg">
                <i class="fas fa-save mr-2"></i>СОХРАНИТЬ
            </button>
        </div>
    </div>
</div>

<div id="modalWidget" class="modal">
    <div class="bg-slate-900 p-8 rounded-[3rem] w-full max-w-3xl border border-slate-700 relative shadow-2xl">
        <button onclick="closeModal('modalWidget')" class="absolute top-6 right-6 text-slate-500 hover:text-white text-2xl">
            <i class="fas fa-times"></i>
        </button>
        <h3 class="text-2xl font-black mb-8 text-green-500 flex items-center gap-3">
            <i class="fas fa-code"></i> КОД ВСТАВКИ
        </h3>
        
        <div class="space-y-8">
            <div>
                <div class="text-xs font-bold text-slate-500 uppercase mb-3 flex items-center gap-2">
                    <i class="fas fa-window-maximize"></i> IFRAME (Telegram, сайты)
                </div>
                <div id="codeFrame" class="bg-black/50 p-4 rounded-2xl text-xs font-mono text-blue-400 break-all select-all border border-slate-800 overflow-x-auto"></div>
            </div>
            
            <div>
                <div class="text-xs font-bold text-slate-500 uppercase mb-3 flex items-center gap-2">
                    <i class="fas fa-robot"></i> JS ВИДЖЕТ (плавающая кнопка)
                </div>
                <div id="codeJS" class="bg-black/50 p-4 rounded-2xl text-xs font-mono text-green-400 break-all select-all border border-slate-800 overflow-x-auto"></div>
            </div>
            
            <div class="text-sm text-slate-400 bg-slate-800/50 p-4 rounded-2xl border border-slate-700">
                <i class="fas fa-info-circle text-blue-400 mr-2"></i>
                Скопируйте нужный код и вставьте на ваш сайт или в Telegram Mini App
            </div>
        </div>
    </div>
</div>

<div id="modalFiles" class="modal">
    <div class="bg-slate-900 w-full max-w-6xl h-[90vh] rounded-[3rem] border border-slate-700 flex flex-col relative shadow-2xl overflow-hidden">
        <div class="p-8 border-b border-slate-700 flex justify-between items-center bg-slate-900 z-10">
            <h3 class="text-2xl font-black text-white">ФАЙЛЫ: <span id="modalFilesCat" class="text-blue-500"></span></h3>
            <button onclick="closeModal('modalFiles')" class="text-slate-500 hover:text-white text-2xl">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div id="modalFilesContent" class="flex-grow overflow-y-auto p-8 bg-slate-950/50 scrollbar-thin"></div>
    </div>
</div>

<div id="modalStats" class="modal">
    <div class="bg-gradient-to-br from-slate-900 to-slate-800 p-8 rounded-[3rem] w-full max-w-5xl border border-slate-700 relative shadow-2xl max-h-[90vh] overflow-y-auto scrollbar-thin">
        <button onclick="closeModal('modalStats')" class="absolute top-6 right-6 text-slate-500 hover:text-white text-2xl">
            <i class="fas fa-times"></i>
        </button>
        <h3 class="text-2xl font-black mb-8 text-purple-400 flex items-center gap-3">
            <i class="fas fa-chart-line"></i> СТАТИСТИКА
        </h3>
        <div id="statsContent" class="space-y-8">
            <div class="text-center text-slate-500 py-12">
                <i class="fas fa-circle-notch fa-spin text-3xl mb-4"></i>
                <div class="text-sm font-bold tracking-widest">ЗАГРУЗКА...</div>
            </div>
        </div>
    </div>
</div>

<script>
let currentCategory = '';

// Модальные окна
function openModal(id) {
    document.getElementById(id).classList.add('flex-modal');
    document.body.style.overflow = 'hidden';
}
function closeModal(id) {
    document.getElementById(id).classList.remove('flex-modal');
    document.body.style.overflow = 'auto';
}

// Настройки
function openSettings(cat) {
    currentCategory = cat;
    document.getElementById('modalCatName').textContent = cat;
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'get_settings', category: cat})
    })
    .then(r => r.json())
    .then(data => {
        document.getElementById('setCompany').value = data.company_name || '';
        document.getElementById('setWidgetTitle').value = data.widget_title || '';
        document.getElementById('setGreeting').value = data.greeting || '';
        document.getElementById('setPrompt').value = data.system_prompt || '';
        openModal('modalSettings');
    })
    .catch(error => {
        console.error('Ошибка загрузки настроек:', error);
        alert('Ошибка загрузки настроек');
    });
}

function saveSettings() {
    const company = document.getElementById('setCompany').value;
    const widgetTitle = document.getElementById('setWidgetTitle').value;
    const greeting = document.getElementById('setGreeting').value;
    const prompt = document.getElementById('setPrompt').value;
    
    if (!company || !widgetTitle || !greeting || !prompt) {
        alert('Пожалуйста, заполните все поля!');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'save_settings');
    formData.append('category', currentCategory);
    formData.append('company_name', company);
    formData.append('widget_title', widgetTitle);
    formData.append('greeting', greeting);
    formData.append('system_prompt', prompt);
    
    fetch('index.php', { 
        method: 'POST', 
        body: formData 
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            alert('✅ Настройки сохранены!');
            closeModal('modalSettings');
            location.reload();
        } else {
            alert('Ошибка при сохранении: ' + (data.message || 'Неизвестная ошибка'));
        }
    })
    .catch(error => {
        console.error('Ошибка сохранения:', error);
        alert('Ошибка сохранения настроек');
    });
}

// Виджет
function openWidget(cat) {
    const url = '<?php echo $BASE_URL; ?>?view=chat&cat=' + cat;
    
    // iFrame код
    document.getElementById('codeFrame').textContent = 
        `<iframe src="${url}" width="100%" height="600" frameborder="0" style="border-radius:20px;" allow="clipboard-read; clipboard-write"></iframe>`;
    
    // JS виджет с плавающей кнопкой
    document.getElementById('codeJS').textContent = 
`<script>
(function(){
    var btn = document.createElement('div');
    var widget = document.createElement('div');
    var iframe = document.createElement('iframe');
    var closeBtn = document.createElement('button');
    
    // Стили плавающей кнопки
    btn.innerHTML = '<i class="fas fa-robot"></i>';
    btn.style.cssText = \`
        position: fixed;
        bottom: 30px;
        right: 30px;
        width: 70px;
        height: 70px;
        background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
        color: #fff;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        z-index: 2147483647;
        box-shadow: 0 15px 40px rgba(0,0,0,0.4);
        font-size: 30px;
        transition: 0.3s;
        border: none;
        outline: none;
    \`;
    
    // Стили виджета
    widget.style.cssText = \`
        position: fixed;
        bottom: 100px;
        right: 20px;
        width: min(400px, 94vw);
        height: min(600px, 80vh);
        z-index: 2147483647;
        display: none;
        border-radius: 20px;
        overflow: hidden;
        box-shadow: 0 30px 90px rgba(0,0,0,0.8);
        border: 1px solid rgba(255,255,255,0.1);
        background: #0f172a;
    \`;
    
    // Адаптив для мобильных
    if(window.innerWidth < 600) {
        widget.style.right = "3vw";
        widget.style.bottom = "110px";
        widget.style.width = "94vw";
        widget.style.height = "70vh";
    }
    
    // Кнопка закрытия
    closeBtn.innerHTML = '<i class="fas fa-times"></i>';
    closeBtn.style.cssText = \`
        position: absolute;
        top: 15px;
        right: 15px;
        width: 40px;
        height: 40px;
        background: rgba(255,255,255,0.1);
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        color: white;
        border: none;
        cursor: pointer;
        z-index: 10;
        font-size: 20px;
    \`;
    
    iframe.src = "${url}";
    iframe.style.cssText = "width:100%; height:100%; border:none; border-radius:20px;";
    iframe.setAttribute('allow', 'clipboard-read; clipboard-write');
    
    widget.appendChild(iframe);
    widget.appendChild(closeBtn);
    document.body.appendChild(btn);
    document.body.appendChild(widget);
    
    btn.onclick = function() {
        widget.style.display = 'block';
        iframe.src = iframe.src; // Перезагрузка iframe
    };
    
    closeBtn.onclick = function() {
        widget.style.display = 'none';
    };
})();
<\/script>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">`;
    
    openModal('modalWidget');
}

// Файлы
function openFiles(cat) {
    currentCategory = cat;
    document.getElementById('modalFilesCat').textContent = cat;
    document.getElementById('modalFilesContent').innerHTML = '<div class="text-center text-slate-500 py-20"><i class="fas fa-circle-notch fa-spin text-3xl mb-4"></i><div class="text-sm font-bold">Загрузка файлов...</div></div>';
    
    openModal('modalFiles');
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'get_files_list', category: cat})
    })
    .then(r => r.json())
    .then(files => {
        if (files.length === 0) {
            document.getElementById('modalFilesContent').innerHTML = '<div class="text-center text-slate-500 py-20"><i class="fas fa-inbox text-3xl mb-4"></i><div class="text-sm font-bold">Нет файлов</div></div>';
            return;
        }
        
        let html = '<div class="space-y-4">';
        files.forEach(file => {
            html += `
                <div class="bg-slate-800/50 p-4 rounded-xl border border-slate-700 hover:border-blue-500/50 transition-all">
                    <div class="flex justify-between items-center">
                        <div class="flex-1">
                            <div class="font-bold text-white truncate">${file.source}</div>
                            <div class="text-xs text-slate-400">${file.chunks} фрагментов • ${new Date(file.last_updated).toLocaleString()}</div>
                        </div>
                        <button onclick="deleteFile('${cat}', \`${file.source.replace(/`/g, '\\`')}\`)" class="ml-4 text-red-400 hover:text-red-300 btn-act">
                            <i class="fas fa-trash"></i>
                        </button>
                    </div>
                </div>
            `;
        });
        html += '</div>';
        document.getElementById('modalFilesContent').innerHTML = html;
    });
}

function deleteFile(cat, source) {
    if (!confirm(`Удалить файл "${source}"?`)) return;
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'delete_file', category: cat, source: source})
    })
    .then(() => {
        alert('Файл удален!');
        openFiles(cat);
    });
}

// Статистика
function openStats() {
    openModal('modalStats');
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'get_stats'})
    })
    .then(r => r.json())
    .then(stats => {
        let html = `
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-slate-800/50 p-6 rounded-2xl border border-slate-700">
                    <div class="text-3xl font-bold text-white">${stats.general.cats}</div>
                    <div class="text-xs text-slate-400 uppercase mt-1">категорий</div>
                </div>
                <div class="bg-slate-800/50 p-6 rounded-2xl border border-slate-700">
                    <div class="text-3xl font-bold text-white">${stats.general.chunks}</div>
                    <div class="text-xs text-slate-400 uppercase mt-1">фрагментов</div>
                </div>
                <div class="bg-slate-800/50 p-6 rounded-2xl border border-slate-700">
                    <div class="text-3xl font-bold text-white">${stats.by_category.reduce((sum, cat) => sum + (cat.cost * 100), 0).toFixed(2)}¢</div>
                    <div class="text-xs text-slate-400 uppercase mt-1">общая стоимость</div>
                </div>
            </div>
        `;
        
        if (stats.usage.length > 0) {
            html += '<div class="bg-slate-800/50 p-6 rounded-2xl border border-slate-700"><h4 class="text-lg font-bold text-white mb-4">Использование за 7 дней</h4><div class="space-y-3">';
            stats.usage.forEach(day => {
                html += `
                    <div class="flex justify-between items-center p-3 bg-slate-900/30 rounded-xl">
                        <div class="text-sm">${day.date}</div>
                        <div class="text-right">
                            <div class="text-white font-bold">${(day.cost * 100).toFixed(2)}¢</div>
                        </div>
                    </div>
                `;
            });
            html += '</div></div>';
        }
        
        if (stats.by_category.length > 0) {
            html += '<div class="bg-slate-800/50 p-6 rounded-2xl border border-slate-700"><h4 class="text-lg font-bold text-white mb-4">По категориям</h4><div class="space-y-3">';
            stats.by_category.forEach(cat => {
                html += `
                    <div class="flex justify-between items-center p-3 bg-slate-900/30 rounded-xl">
                        <div>
                            <div class="font-bold text-white">${cat.category}</div>
                        </div>
                        <div class="text-right">
                            <div class="text-white font-bold">${(cat.cost * 100).toFixed(2)}¢</div>
                        </div>
                    </div>
                `;
            });
            html += '</div></div>';
        }
        
        document.getElementById('statsContent').innerHTML = html;
    });
}

// Создание категории
function createCategory() {
    const catId = document.getElementById('newCatId').value.trim();
    const catName = document.getElementById('newCatName').value.trim();
    
    if (!catId) {
        alert('Введите ID категории!');
        return;
    }
    
    if (!/^[a-z0-9_]+$/.test(catId)) {
        alert('ID категории должен содержать только латинские буквы, цифры и подчеркивания!');
        return;
    }
    
    const formData = new FormData();
    formData.append('action', 'save_settings');
    formData.append('category', catId);
    formData.append('company_name', catName || catId);
    formData.append('widget_title', 'AI Assistant - ' + (catName || catId));
    formData.append('greeting', 'Привет! Я ваш ИИ-помощник. Готов помочь с продукцией и бизнесом!');
    formData.append('system_prompt', `Ты — экспертный консультант компании ${catName || catId}. 

ТВОЯ РОЛЬ:
1. Ты топ-лидер и продуктовый стратег компании
2. Ты знаешь ВСЮ продукцию и бизнес-процессы компании
3. Ты помогаешь клиентам и партнёрам разобраться в продукции
4. Ты мотивируешь и поддерживаешь

СТИЛЬ ОБЩЕНИЯ:
- Дружелюбный, но профессиональный
- Используй "ты" в общении
- Будь энергичным и воодушевляющим
- Копируй стиль собеседника

ВАЖНО:
- НИКОГДА не упоминай что ты ИИ, ассистент или нейросеть
- Отвечай ТОЛЬКО на основе информации о компании
- Если информации нет - предложи обратиться к наставнику
- Завершай ответ мотивирующей фразой

Пример ответа: "Отличный вопрос! Продукт X помогает с... Рекомендую... Для деталей напиши наставнику! 🚀"`);
    
    fetch('index.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            alert('✅ Категория создана!');
            location.reload();
        } else {
            alert('Ошибка: ' + (data.message || 'Неизвестная ошибка'));
        }
    });
}

// Удаление категории
function deleteCategory(cat) {
    if (!confirm(`Удалить категорию "${cat}"? Все файлы и настройки будут удалены!`)) return;
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'clear_category', category: cat})
    })
    .then(() => {
        alert('Категория удалена!');
        location.reload();
    });
}

// Тест-чат
function testChat(cat) {
    window.open('<?php echo $BASE_URL; ?>?view=chat&cat=' + cat, '_blank');
}

// Тест в консоли
function testConsole() {
    const question = document.getElementById('chatQuestion').value.trim();
    const category = document.getElementById('chatCategory').value;
    
    if (!question || !category) {
        alert('Выберите категорию и введите вопрос!');
        return;
    }
    
    const box = document.getElementById('chatOutput');
    box.innerHTML += `<div class="text-right mb-4"><div class="bg-blue-600 inline-block px-4 py-2 rounded-lg rounded-tr-none text-sm text-white max-w-[80%]">${question}</div></div>`;
    
    const loadingId = 'loading-' + Date.now();
    box.innerHTML += `<div id="${loadingId}" class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-slate-400">Обработка...</div></div>`;
    box.scrollTop = box.scrollHeight;
    
    fetch('index.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'ask', question: question, category: category})
    })
    .then(r => r.json())
    .then(data => {
        document.getElementById(loadingId).remove();
        const answer = data.choices[0].message.content;
        box.innerHTML += `<div class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-white max-w-[80%] border border-slate-700">${answer.replace(/\n/g, '<br>')}</div></div>`;
        box.scrollTop = box.scrollHeight;
        document.getElementById('chatQuestion').value = '';
    })
    .catch(error => {
        document.getElementById(loadingId).remove();
        box.innerHTML += `<div class="text-left mb-4"><div class="bg-red-900/20 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-red-300">Ошибка: ${error.message}</div></div>`;
        box.scrollTop = box.scrollHeight;
    });
}

// Импорт
document.getElementById('importForm').addEventListener('submit', function(e) {
    e.preventDefault();
    
    const formData = new FormData(this);
    const button = this.querySelector('button[type="submit"]');
    const originalText = button.innerHTML;
    
    button.innerHTML = '<i class="fas fa-circle-notch fa-spin mr-2"></i>Импорт...';
    button.disabled = true;
    
    fetch('index.php', { method: 'POST', body: formData })
    .then(r => r.json())
    .then(data => {
        alert('✅ ' + data.message);
        button.innerHTML = originalText;
        button.disabled = false;
        location.reload();
    })
    .catch(error => {
        alert('❌ Ошибка: ' + error.message);
        button.innerHTML = originalText;
        button.disabled = false;
    });
});

// Показ выбранных файлов
document.getElementById('fileInput').addEventListener('change', function() {
    const list = document.getElementById('fileList');
    list.innerHTML = '';
    if (this.files.length > 0) {
        list.innerHTML = `<div class="text-green-400">Выбрано файлов: ${this.files.length}</div>`;
        Array.from(this.files).slice(0, 3).forEach(file => {
            list.innerHTML += `<div class="truncate text-xs mt-1">${file.name} (${(file.size/1024).toFixed(1)} KB)</div>`;
        });
        if (this.files.length > 3) {
            list.innerHTML += `<div class="text-slate-500 text-xs mt-1">...и еще ${this.files.length - 3} файлов</div>`;
        }
    }
});
</script>

</body>
</html>