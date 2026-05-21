<?php
session_start();
require_once 'config.php';

// Логика Входа
if (isset($_POST['login_action'])) {
    if ($_POST['user'] === ADMIN_LOGIN && $_POST['pass'] === ADMIN_PASS) {
        $_SESSION['auth'] = true;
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
    $res = $db->query("SELECT * FROM ai_category_settings WHERE category = '$cat'");
    $settings = $res->fetch_assoc() ?: ['greeting' => 'Привет!', 'company_name' => 'AI', 'widget_title' => 'Чат'];
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <!-- FIX: interactive-widget=resizes-content критически важен для iOS клавиатуры -->
        <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, interactive-widget=resizes-content">
        <title><?php echo htmlspecialchars($settings['widget_title']); ?></title>
        <script src="https://cdn.tailwindcss.com"></script>
        <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
        <style>
            /* FIX: Жестко фиксируем высоту окна, чтобы iOS не скакал */
            html, body { height: 100%; margin: 0; padding: 0; overflow: hidden; background: #0f172a; }
            body { color: white; -webkit-tap-highlight-color: transparent; display: flex; flex-direction: column; }
            
            /* Скроллбар */
            ::-webkit-scrollbar { width: 4px; }
            ::-webkit-scrollbar-track { background: transparent; }
            ::-webkit-scrollbar-thumb { background: #334155; border-radius: 2px; }
            
            .select-text { user-select: text; -webkit-user-select: text; }
            
            /* FIX: Специальный класс для мобильной панели ввода */
            .input-fixed-mobile {
                position: fixed;
                bottom: 0;
                left: 0;
                right: 0;
                background: #0f172a;
                z-index: 50;
            }
        </style>
    </head>
    <body>
        <!-- КРАСИВОЕ УВЕДОМЛЕНИЕ (TOAST) - Вместо Alert -->
        <div id="customToast" class="fixed top-4 left-1/2 transform -translate-x-1/2 bg-emerald-500 text-white px-6 py-3 rounded-full shadow-2xl transition-all duration-300 opacity-0 pointer-events-none z-[100] flex items-center gap-2 translate-y-[-20px] font-bold text-sm">
            <i class="fas fa-check-circle"></i> <span>Текст скопирован!</span>
        </div>

        <!-- ШАПКА -->
        <div class="p-4 bg-slate-900 border-b border-white/10 flex justify-between items-center z-20 shadow-md shrink-0">
            <div class="font-bold flex items-center gap-2 truncate">
                <div class="w-8 h-8 rounded-full bg-gradient-to-br from-blue-600 to-cyan-500 flex items-center justify-center shadow-lg">
                    <i class="fas fa-robot text-xs"></i>
                </div>
                <span class="text-sm"><?php echo htmlspecialchars($settings['company_name']); ?></span>
            </div>
            
            <!-- FIX: Отступ mr-20 (80px), чтобы кнопка не перекрывалась крестиком -->
            <button onclick="clearChat()" class="w-8 h-8 rounded-full bg-slate-800 text-slate-400 hover:text-red-400 hover:bg-slate-700 active:bg-slate-600 flex items-center justify-center transition mr-20" title="Очистить историю">
                <i class="fas fa-trash-alt text-xs"></i>
            </button>
        </div>

        <!-- ОКНО СООБЩЕНИЙ -->
        <div id="messages" class="flex-1 overflow-y-auto p-4 pb-[100px] space-y-4 bg-[#0f172a] z-0 w-full">
            <div class="flex flex-col gap-1 items-start max-w-[90%]">
                <div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 select-text">
                    <span class="bot-text"><?php echo nl2br(htmlspecialchars($settings['greeting'])); ?></span>
                </div>
            </div>
        </div>

        <!-- ПАНЕЛЬ ВВОДА (FIXED) -->
        <div id="inputArea" class="input-fixed-mobile p-3 border-t border-white/10 flex items-end gap-2 safe-area-bottom shadow-[0_-5px_20px_rgba(0,0,0,0.5)]">
            <button onclick="startVoice('q')" id="micBtn" class="w-11 h-11 mb-0.5 rounded-xl bg-slate-800 text-slate-400 hover:text-white transition flex-shrink-0 flex items-center justify-center" style="display: none;"> <!-- Скрыт по умолчанию -->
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

            // --- ПРОВЕРКА ПОДДЕРЖКИ ГОЛОСА ---
            if ('webkitSpeechRecognition' in window) {
                if (window.location.protocol === 'https:' || window.location.hostname === 'localhost') {
                    micBtn.style.display = 'flex';
                }
            }
            
            textarea.addEventListener('input', function() {
                this.style.height = 'auto';
                this.style.height = Math.min(this.scrollHeight, 120) + 'px';
            });

            textarea.addEventListener('keydown', function(e) {
                if(e.key === 'Enter' && !e.shiftKey && window.innerWidth > 768) {
                    e.preventDefault();
                    send();
                }
            });

            // --- FIX ДЛЯ iOS КЛАВИАТУРЫ ---
            textarea.addEventListener('focus', function() {
                setTimeout(() => {
                    messages.scrollTop = messages.scrollHeight;
                    document.getElementById('inputArea').scrollIntoView(false);
                }, 300);
            });

            function clearChat() {
                if(confirm('Очистить переписку?')) {
                    messages.innerHTML = '';
                    const greeting = `<?php echo str_replace(["\r", "\n"], "", nl2br(htmlspecialchars($settings['greeting']))); ?>`;
                    messages.innerHTML = `<div class="flex flex-col gap-1 items-start max-w-[90%]"><div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 select-text"><span class="bot-text">${greeting}</span></div></div>`;
                }
            }

            // --- КРАСИВОЕ УВЕДОМЛЕНИЕ (TOAST) ---
            function showToast() {
                const toast = document.getElementById('customToast');
                toast.classList.remove('opacity-0', 'translate-y-[-20px]');
                setTimeout(() => {
                    toast.classList.add('opacity-0', 'translate-y-[-20px]');
                }, 2000);
            }

            // Функция Копирования (ИСПРАВЛЕНА: Чистит звездочки и показывает Toast)
            function copyText(btn) {
                const textContainer = btn.parentElement.querySelector('.bot-text');
                if (!textContainer) return;
                
                // Убираем Markdown звездочки перед копированием
                let text = textContainer.innerText.replace(/\*\*/g, '');

                navigator.clipboard.writeText(text).then(() => {
                    const icon = btn.querySelector('i');
                    const originalClass = icon.className;
                    icon.className = 'fas fa-check text-emerald-400';
                    btn.classList.add('bg-emerald-500/10');
                    
                    showToast(); // Показываем красивое уведомление

                    setTimeout(() => {
                        icon.className = originalClass;
                        btn.classList.remove('bg-emerald-500/10');
                    }, 2000);
                }).catch(err => {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                    showToast();
                });
            }

            async function send() {
                const val = textarea.value.trim();
                if(!val) return;
                
                messages.innerHTML += `
                    <div class="flex flex-col gap-1 items-end ml-auto max-w-[90%]">
                        <div class="bg-blue-600 p-3 px-4 rounded-2xl rounded-tr-none text-sm text-white leading-relaxed shadow-md select-text">
                            ${val.replace(/\n/g, '<br>')}
                        </div>
                    </div>`;
                
                textarea.value = '';
                textarea.style.height = '44px';
                messages.scrollTop = messages.scrollHeight;

                const loadingId = 'load-' + Date.now();
                messages.innerHTML += `
                    <div id="${loadingId}" class="flex flex-col gap-1 items-start max-w-[90%]">
                        <div class="bg-slate-800 p-3 rounded-2xl rounded-tl-none text-xs text-slate-400 animate-pulse flex items-center gap-2">
                            <i class="fas fa-circle-notch fa-spin"></i> Печатает...
                        </div>
                    </div>`;
                messages.scrollTop = messages.scrollHeight;

                try {
                    const formData = new FormData();
                    formData.append('action', 'ask');
                    formData.append('question', val);
                    formData.append('category', cat);
                    
                    const res = await fetch('api.php', { method: 'POST', body: formData });
                    const data = await res.json();
                    
                    document.getElementById(loadingId).remove();
                    const ans = data.choices ? data.choices[0].message.content : (data.error || 'Ошибка связи');
                    
                    // --- FIX: ПАРСЕР MARKDOWN (Делает текст жирным) ---
                    const formattedAns = ans
                        .replace(/\*\*(.*?)\*\*/g, '<b class="text-white font-bold">$1</b>') 
                        .replace(/\n/g, '<br>');

                    messages.innerHTML += `
                        <div class="flex flex-col gap-1 items-start max-w-[95%] group">
                            <div class="bg-slate-800 p-4 rounded-2xl rounded-tl-none text-sm leading-relaxed shadow-sm border border-slate-700/50 relative pr-10 select-text">
                                <span class="bot-text">${formattedAns}</span>
                                <button onclick="copyText(this)" class="absolute top-2 right-2 w-8 h-8 rounded-lg bg-slate-700/50 text-slate-400 hover:text-white hover:bg-slate-600 transition flex items-center justify-center backdrop-blur-sm z-10" title="Скопировать">
                                    <i class="fas fa-copy text-xs"></i>
                                </button>
                            </div>
                        </div>`;
                    
                    messages.scrollTop = messages.scrollHeight;
                } catch(e) {
                    document.getElementById(loadingId).innerText = 'Ошибка сети';
                }
            }

            function startVoice(inputId) {
                if (!('webkitSpeechRecognition' in window)) {
                    alert('Ваш браузер не поддерживает голосовой ввод.');
                    return;
                }
                
                const recognition = new webkitSpeechRecognition();
                recognition.lang = 'ru-RU';
                recognition.interimResults = true; 
                recognition.continuous = false;
                
                const btn = document.getElementById('micBtn');
                const icon = btn.querySelector('i');
                const txt = document.getElementById(inputId); 
                
                recognition.onerror = function(event) {
                    if (event.error === 'not-allowed') alert('Доступ к микрофону запрещен.');
                    icon.className = 'fas fa-microphone';
                    btn.classList.remove('bg-red-600', 'text-white', 'animate-pulse');
                    btn.classList.add('bg-slate-800', 'text-slate-400');
                };

                recognition.onstart = function() {
                    icon.className = 'fas fa-stop text-red-500 animate-pulse';
                    btn.classList.remove('bg-slate-800', 'text-slate-400');
                    btn.classList.add('bg-red-600', 'text-white', 'animate-pulse');
                };
                
                recognition.onend = function() {
                    icon.className = 'fas fa-microphone';
                    btn.classList.remove('bg-red-600', 'text-white', 'animate-pulse');
                    btn.classList.add('bg-slate-800', 'text-slate-400');
                };
                
                recognition.onresult = function(event) {
                    let final_transcript = '';
                    let interim_transcript = '';
                    for (let i = event.resultIndex; i < event.results.length; ++i) {
                        if (event.results[i].isFinal) {
                            final_transcript += event.results[i][0].transcript;
                        } else {
                            interim_transcript += event.results[i][0].transcript;
                        }
                    }
                    if (final_transcript || interim_transcript) {
                        txt.value = final_transcript + interim_transcript;
                        txt.style.height = 'auto';
                        txt.style.height = txt.scrollHeight + 'px';
                    }
                };
                recognition.start();
            }
        </script>
    </body>
    </html>
    <?php
    exit;
}

// === АДМИНКА ===
if (!isset($_SESSION['auth']) || !$_SESSION['auth']): ?>
<!DOCTYPE html>
<html lang="ru">
<head><title>Login</title><script src="https://cdn.tailwindcss.com"></script></head>
<body class="bg-slate-950 flex items-center justify-center h-screen text-white">
    <form method="POST" class="bg-slate-900 p-10 rounded-3xl border border-slate-800 w-96 shadow-2xl">
        <h1 class="text-2xl font-bold mb-6 text-center text-blue-400">AI SYSTEM LOGIN</h1>
        <?php if(isset($error)): ?><div class="text-red-500 mb-4 text-center"><?php echo $error; ?></div><?php endif; ?>
        <input type="hidden" name="login_action" value="1">
        <input name="user" placeholder="Login" class="w-full bg-slate-800 p-4 rounded-xl mb-4 text-white border border-slate-700 focus:border-blue-500 outline-none transition">
        <input type="password" name="pass" placeholder="Password" class="w-full bg-slate-800 p-4 rounded-xl mb-6 text-white border border-slate-700 focus:border-blue-500 outline-none transition">
        <button class="w-full bg-blue-600 py-4 rounded-xl font-bold hover:bg-blue-500 transition shadow-lg shadow-blue-500/20">ВОЙТИ</button>
    </form>
</body>
</html>
<?php exit; endif; ?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>AI MLM PRO PANEL</title>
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
    </style>
</head>
<body class="p-6">
<div class="max-w-7xl mx-auto">
    <header class="flex justify-between items-center mb-10">
        <div>
            <h1 class="text-4xl font-black bg-gradient-to-r from-blue-400 to-purple-400 text-transparent bg-clip-text">AI MLM NEXUS</h1>
            <p class="text-slate-500 text-xs tracking-[0.3em] font-bold mt-1">CONTROL PANEL</p>
        </div>
        <a href="?logout=1" class="bg-slate-800 px-4 py-2 rounded-lg hover:bg-red-900/50 transition"><i class="fas fa-power-off"></i></a>
    </header>

    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-10">
        <div class="bg-slate-800/50 border-2 border-dashed border-slate-700 rounded-3xl p-6 flex flex-col items-center justify-center cursor-pointer hover:border-blue-500 transition group" onclick="createCategory()">
            <div class="w-16 h-16 bg-slate-800 rounded-full flex items-center justify-center text-slate-500 group-hover:text-blue-400 group-hover:bg-blue-500/10 transition mb-4">
                <i class="fas fa-plus text-2xl"></i>
            </div>
            <div class="font-bold text-slate-400 group-hover:text-white">Новая компания</div>
        </div>

        <?php
        $res = $db->query("SELECT s.*, (SELECT COUNT(*) FROM ai_knowledge_base k WHERE k.category = s.category) as files_count FROM ai_category_settings s");
        while($row = $res->fetch_assoc()):
        ?>
        <div class="glass p-6 rounded-3xl hover:bg-slate-800 transition relative group">
            <h3 class="font-bold text-xl mb-1"><?php echo htmlspecialchars($row['company_name'] ?: $row['category']); ?></h3>
            <div class="text-xs text-slate-500 font-mono mb-4">ID: <?php echo $row['category']; ?></div>
            
            <div class="flex items-center gap-4 text-sm text-slate-400 mb-6">
                <div><i class="fas fa-file-alt text-blue-400"></i> <?php echo $row['files_count']; ?> чанков</div>
            </div>

            <div class="flex gap-2">
                <button onclick="openSettings('<?php echo $row['category']; ?>')" class="flex-1 bg-slate-700 py-2 rounded-xl hover:bg-blue-600 transition text-sm font-bold">Настройки</button>
                <button onclick="openFiles('<?php echo $row['category']; ?>')" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-purple-600 transition text-sm" title="Файлы"><i class="fas fa-folder-open"></i></button>
                <button onclick="openWidget('<?php echo $row['category']; ?>')" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-green-600 transition text-sm" title="Код"><i class="fas fa-code"></i></button>
                <button onclick="deleteCategory('<?php echo $row['category']; ?>')" class="w-10 bg-slate-700 py-2 rounded-xl hover:bg-red-600 transition text-sm" title="Удалить"><i class="fas fa-trash"></i></button>
            </div>
        </div>
        <?php endwhile; ?>
    </div>
    
    <div class="glass p-8 rounded-3xl">
        <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-cloud-upload-alt text-blue-400"></i> Загрузка знаний</h2>
        <form id="importForm" class="flex gap-4 items-start">
            <div class="flex-1">
                <select name="category" required class="w-full bg-slate-900 border border-slate-700 p-4 rounded-xl text-white mb-2">
                    <option value="">Выберите компанию для обучения...</option>
                    <?php 
                    $res->data_seek(0);
                    while($row = $res->fetch_assoc()): ?>
                        <option value="<?php echo $row['category']; ?>"><?php echo htmlspecialchars($row['company_name']); ?></option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div class="flex-1">
                <input type="file" name="files[]" multiple class="block w-full text-sm text-slate-400 file:mr-4 file:py-4 file:px-6 file:rounded-xl file:border-0 file:text-sm file:font-semibold file:bg-blue-600 file:text-white hover:file:bg-blue-500 cursor-pointer bg-slate-900 rounded-xl border border-slate-700">
            </div>
            <button type="submit" class="bg-gradient-to-r from-green-500 to-emerald-600 px-8 py-4 rounded-xl font-bold hover:shadow-lg hover:shadow-green-500/20 transition">ЗАГРУЗИТЬ</button>
        </form>
    </div>
    
    <!-- ТЕСТОВЫЙ ЧАТ АДМИНА -->
    <div class="glass p-8 rounded-3xl mt-8">
         <h2 class="text-2xl font-bold mb-6 flex items-center gap-2"><i class="fas fa-vial text-pink-400"></i> Тестовый чат</h2>
         <div class="flex gap-3">
             <select id="chatCategory" class="w-1/3 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white">
                 <option value="">Выберите категорию...</option>
                 <?php 
                 $res->data_seek(0);
                 while($row = $res->fetch_assoc()): ?>
                     <option value="<?php echo $row['category']; ?>"><?php echo htmlspecialchars($row['company_name']); ?></option>
                 <?php endwhile; ?>
             </select>
             
             <button onclick="startVoice('chatQuestion', 'adminMicBtn')" id="adminMicBtn" class="w-14 bg-slate-800 text-slate-400 hover:text-white hover:bg-slate-700 rounded-xl flex items-center justify-center transition">
                 <i class="fas fa-microphone"></i>
             </button>
             
             <input id="chatQuestion" placeholder="Вопрос для теста..." class="flex-1 bg-slate-900 border border-slate-700 p-4 rounded-xl text-white">
             <button onclick="testConsole()" class="bg-gradient-to-r from-purple-600 to-pink-500 w-16 rounded-xl hover:opacity-90 flex items-center justify-center shadow-lg">
                 <i class="fas fa-paper-plane"></i>
             </button>
         </div>
         <div id="chatOutput" class="mt-6 h-64 overflow-y-auto bg-slate-950/50 rounded-2xl p-4 border border-slate-800 custom-scroll space-y-3"></div>
    </div>
</div>

<div id="modalSettings" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-2xl border border-slate-700 shadow-2xl relative">
        <button onclick="closeModal('modalSettings')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6">Настройки AI</h2>
        <input type="hidden" id="setCurrentCat">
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
            <button onclick="saveSettings()" class="w-full bg-blue-600 py-4 rounded-xl font-bold hover:bg-blue-500 transition mt-4">СОХРАНИТЬ ИЗМЕНЕНИЯ</button>
        </div>
    </div>
</div>

<div id="modalWidget" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] overflow-y-auto">
        <button onclick="closeModal('modalWidget')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6 text-green-400"><i class="fas fa-code mr-2"></i>Интеграция</h2>
        
        <div class="mb-8">
            <h3 class="text-white font-bold mb-2 flex items-center gap-2"><i class="fas fa-link text-blue-500"></i> Прямая ссылка</h3>
            <div class="bg-black p-4 rounded-xl font-mono text-sm text-slate-300 break-all select-all border border-slate-800" id="widgetLink"></div>
            <a id="testLink" href="#" target="_blank" class="mt-2 text-blue-400 hover:text-blue-300 text-sm font-bold inline-block">Открыть в новом окне <i class="fas fa-external-link-alt ml-1"></i></a>
        </div>

        <div class="mb-8">
            <h3 class="text-white font-bold mb-2 flex items-center gap-2"><i class="fas fa-window-maximize text-purple-500"></i> iFrame</h3>
            <textarea id="codeFrame" readonly class="w-full h-24 bg-black p-4 rounded-xl font-mono text-sm text-purple-300 border border-slate-800 focus:outline-none"></textarea>
        </div>

        <div>
            <h3 class="text-white font-bold mb-2 flex items-center gap-2"><i class="fas fa-robot text-yellow-500"></i> JS Виджет (Кнопка)</h3>
            <p class="text-xs text-slate-500 mb-2">На телефоне открывается во весь экран, на ПК — окном.</p>
            <textarea id="codeWidget" readonly class="w-full h-48 bg-black p-4 rounded-xl font-mono text-sm text-yellow-300 border border-slate-800 focus:outline-none"></textarea>
        </div>
    </div>
</div>

<div id="modalFiles" class="modal">
    <div class="bg-slate-900 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] overflow-y-auto">
        <button onclick="closeModal('modalFiles')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-2xl font-bold mb-6 text-purple-400"><i class="fas fa-folder-open mr-2"></i>Файлы базы знаний</h2>
        <div id="filesListContent" class="space-y-3"></div>
    </div>
</div>

<div id="modalChunks" class="modal" style="z-index: 60;">
    <div class="bg-slate-950 p-8 rounded-3xl w-full max-w-4xl border border-slate-700 shadow-2xl relative max-h-[90vh] flex flex-col">
        <button onclick="closeModal('modalChunks')" class="absolute top-4 right-4 w-8 h-8 bg-slate-800 rounded-full flex items-center justify-center hover:bg-red-500 transition"><i class="fas fa-times"></i></button>
        <h2 class="text-xl font-bold mb-2 text-blue-400"><i class="fas fa-align-left mr-2"></i>Просмотр текста</h2>
        <h3 id="chunkFileName" class="text-sm text-slate-500 mb-4 font-mono"></h3>
        <div id="chunksListContent" class="space-y-4 overflow-y-auto pr-2 custom-scroll flex-1"></div>
    </div>
</div>

<script>
async function openSettings(cat) {
    Swal.fire({title: 'Загрузка...', didOpen: () => Swal.showLoading()});
    try {
        const formData = new FormData(); formData.append('action', 'get_settings'); formData.append('category', cat);
        const res = await fetch('api.php', { method: 'POST', body: formData });
        const data = await res.json();

        document.getElementById('setCurrentCat').value = cat;
        document.getElementById('setCompany').value = data.company_name || '';
        document.getElementById('setTitle').value = data.widget_title || '';
        document.getElementById('setGreeting').value = data.greeting || '';
        document.getElementById('setPrompt').value = data.system_prompt || '';
        document.getElementById('setLearning').checked = (data.enable_learning == 1);
        
        Swal.close();
        document.getElementById('modalSettings').classList.add('active');
    } catch (e) { Swal.fire('Ошибка', e.message, 'error'); }
}

async function saveSettings() {
    const cat = document.getElementById('setCurrentCat').value;
    const formData = new FormData();
    formData.append('action', 'save_settings');
    formData.append('category', cat);
    formData.append('company_name', document.getElementById('setCompany').value);
    formData.append('widget_title', document.getElementById('setTitle').value);
    formData.append('greeting', document.getElementById('setGreeting').value);
    formData.append('system_prompt', document.getElementById('setPrompt').value);
    formData.append('enable_learning', document.getElementById('setLearning').checked ? 1 : 0);

    Swal.fire({title: 'Сохранение...', didOpen: () => Swal.showLoading()});
    const res = await fetch('api.php', { method: 'POST', body: formData });
    const data = await res.json();
    if(data.status === 'success') Swal.fire('Успех', 'Настройки сохранены!', 'success').then(() => location.reload());
    else Swal.fire('Ошибка', data.message, 'error');
}

async function createCategory() {
    const { value: name } = await Swal.fire({ title: 'Название новой компании', input: 'text', inputPlaceholder: 'Например: Greenway', showCancelButton: true });
    if (name) {
        const id = name.toLowerCase().replace(/[^a-z0-9]/g, '');
        const formData = new FormData();
        formData.append('action', 'save_settings'); formData.append('category', id); formData.append('company_name', name);
        formData.append('system_prompt', 'Ты эксперт компании ' + name + '.');
        await fetch('api.php', { method: 'POST', body: formData }); location.reload();
    }
}

function deleteCategory(cat) {
    Swal.fire({ title: 'Вы уверены?', text: "Удалятся все файлы и настройки!", icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Да, удалить' }).then(async (result) => {
        if (result.isConfirmed) {
            const formData = new FormData(); formData.append('action', 'clear_category'); formData.append('category', cat);
            await fetch('api.php', { method: 'POST', body: formData }); location.reload();
        }
    })
}

async function openFiles(cat) {
    document.getElementById('setCurrentCat').value = cat;
    Swal.fire({title: 'Загрузка списка...', didOpen: () => Swal.showLoading()});
    try {
        const formData = new FormData(); formData.append('action', 'get_files_list'); formData.append('category', cat);
        const res = await fetch('api.php', { method: 'POST', body: formData });
        const files = await res.json();
        
        Swal.close();
        const container = document.getElementById('filesListContent');
        if (files.length === 0) container.innerHTML = '<div class="text-center text-slate-500 py-10">Нет загруженных файлов</div>';
        else {
            let html = '';
            files.forEach(f => {
                const safeSource = f.source.replace(/'/g, "\\'");
                html += `
                <div class="bg-slate-800 p-4 rounded-2xl flex justify-between items-center border border-slate-700 hover:border-slate-500 transition">
                    <div>
                        <div class="font-bold text-white text-lg"><i class="fas fa-file-alt text-slate-500 mr-2"></i>${f.source}</div>
                        <div class="text-xs text-slate-500 mt-1">${f.chunks} фрагментов • Обновлен: ${f.last_updated}</div>
                    </div>
                    <div class="flex gap-2">
                        <button onclick="viewChunks('${cat}', '${safeSource}')" class="bg-blue-600 hover:bg-blue-500 px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-2"><i class="fas fa-eye"></i> Текст</button>
                        <button onclick="deleteFile('${cat}', '${safeSource}')" class="bg-red-900/50 hover:bg-red-600 text-red-200 px-4 py-2 rounded-xl text-xs font-bold transition"><i class="fas fa-trash"></i></button>
                    </div>
                </div>`;
            });
            container.innerHTML = html;
        }
        document.getElementById('modalFiles').classList.add('active');
    } catch(e) { Swal.fire('Ошибка', 'Не удалось получить список файлов', 'error'); }
}

async function viewChunks(cat, source) {
    document.getElementById('chunkFileName').innerText = source;
    document.getElementById('chunksListContent').innerHTML = '<div class="text-center py-10"><i class="fas fa-circle-notch fa-spin"></i> Загрузка текста...</div>';
    document.getElementById('modalChunks').classList.add('active');
    try {
        const formData = new FormData(); formData.append('action', 'get_chunks'); formData.append('category', cat); formData.append('source', source);
        const res = await fetch('api.php', { method: 'POST', body: formData });
        const chunks = await res.json();
        const container = document.getElementById('chunksListContent');
        if (chunks.length === 0) container.innerHTML = '<div class="text-center text-slate-500">Нет текста</div>';
        else {
            let html = '';
            chunks.forEach((chunk, index) => {
                html += `
                <div class="bg-slate-900 p-4 rounded-xl border border-slate-800">
                    <div class="flex justify-between items-center mb-2">
                        <span class="text-xs font-bold text-blue-500 uppercase">Фрагмент #${index + 1} (ID: ${chunk.id})</span>
                        <span class="text-xs text-slate-600">${chunk.len} символов</span>
                    </div>
                    <div class="text-sm text-slate-300 font-mono whitespace-pre-wrap leading-relaxed">${chunk.content.replace(/</g, "&lt;").replace(/>/g, "&gt;")}</div>
                </div>`;
            });
            container.innerHTML = html;
        }
    } catch(e) { document.getElementById('chunksListContent').innerHTML = '<div class="text-red-500 text-center">Ошибка загрузки</div>'; }
}

async function deleteFile(cat, source) {
    const result = await Swal.fire({ title: 'Удалить файл?', text: source, icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33', confirmButtonText: 'Удалить' });
    if (result.isConfirmed) {
        try {
            const formData = new FormData(); formData.append('action', 'delete_file'); formData.append('category', cat); formData.append('source', source);
            await fetch('api.php', { method: 'POST', body: formData }); openFiles(cat); Swal.fire('Удалено', '', 'success');
        } catch(e) { Swal.fire('Ошибка', 'Не удалось удалить файл', 'error'); }
    }
}

function testConsole() {
    const question = document.getElementById('chatQuestion').value.trim();
    const category = document.getElementById('chatCategory').value;
    if (!question || !category) { Swal.fire('Ошибка', 'Выберите категорию и введите вопрос!', 'warning'); return; }
    const box = document.getElementById('chatOutput');
    box.innerHTML += `<div class="text-right mb-4"><div class="bg-blue-600 inline-block px-4 py-2 rounded-lg rounded-tr-none text-sm text-white max-w-[80%]">${question}</div></div>`;
    const loadingId = 'loading-' + Date.now();
    box.innerHTML += `<div id="${loadingId}" class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-slate-400 animate-pulse">Думаю...</div></div>`;
    box.scrollTop = box.scrollHeight;
    
    const formData = new FormData(); formData.append('action', 'ask'); formData.append('question', question); formData.append('category', category);
    fetch('api.php', { method: 'POST', body: formData }).then(r => r.json()).then(data => {
        document.getElementById(loadingId).remove();
        const ans = data.choices ? data.choices[0].message.content : 'Ошибка';
        
        // FIX: Парсим жирный текст (Markdown) для админки тоже
        const formattedAns = ans
            .replace(/\*\*(.*?)\*\*/g, '<b class="text-white font-bold">$1</b>')
            .replace(/\n/g, '<br>');

        box.innerHTML += `<div class="text-left mb-4"><div class="bg-slate-800 inline-block px-4 py-2 rounded-lg rounded-tl-none text-sm text-white max-w-[80%] border border-slate-700 select-text">${formattedAns}</div></div>`;
        box.scrollTop = box.scrollHeight;
        document.getElementById('chatQuestion').value = '';
    });
}

function startVoice(inputId, btnId) {
    // 1. Проверка HTTPS
    if (window.location.protocol !== 'https:' && window.location.hostname !== 'localhost') {
        alert('Ошибка: Голосовой ввод работает только на HTTPS!'); return;
    }
    
    if (!('webkitSpeechRecognition' in window)) { Swal.fire('Увы', 'Нужен Chrome.', 'warning'); return; }
    const recognition = new webkitSpeechRecognition(); recognition.lang = 'ru-RU'; recognition.interimResults = false;
    const btn = document.getElementById(btnId || 'micBtn'); let icon = null; if(btn) icon = btn.querySelector('i');
    
    // 2. Ловим ошибки
    recognition.onerror = function(event) {
        console.error('Ошибка Speech API:', event.error);
        if (event.error === 'not-allowed') alert('Доступ к микрофону заблокирован.');
        else if (event.error !== 'no-speech') alert('Ошибка: ' + event.error);
        
        if(btn && icon) { icon.className = 'fas fa-microphone'; btn.classList.remove('bg-red-600', 'text-white', 'animate-pulse'); btn.classList.add('bg-slate-800', 'text-slate-400'); }
    };

    recognition.onstart = function() { if(btn && icon) { icon.className = 'fas fa-stop'; btn.classList.add('bg-red-600', 'text-white', 'animate-pulse'); btn.classList.remove('bg-slate-800', 'text-slate-400'); } };
    recognition.onend = function() { if(btn && icon) { icon.className = 'fas fa-microphone'; btn.classList.remove('bg-red-600', 'text-white', 'animate-pulse'); btn.classList.add('bg-slate-800', 'text-slate-400'); } };
    recognition.onresult = function(event) { const text = event.results[0][0].transcript; document.getElementById(inputId).value = text; };
    recognition.start();
}

function openWidget(cat) {
    const link = window.location.href.split('?')[0] + '?view=chat&cat=' + cat;
    document.getElementById('widgetLink').innerText = link;
    document.getElementById('testLink').href = link;
    
    const iframeCode = `<iframe src="${link}" width="100%" height="600" frameborder="0" style="border-radius: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);"></iframe>`;
    document.getElementById('codeFrame').value = iframeCode;
    
    // --- ОБНОВЛЕННЫЙ КОД ВИДЖЕТА (FIX ДЛЯ МОБИЛЬНЫХ) ---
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
        // МОБИЛЬНЫЙ СТИЛЬ: INSET 0 (Крепим к краям, а не height 100%)
        // Это решает проблему клавиатуры, которая сдвигает экран
        box.style.cssText = "position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100dvh;background:#0f172a;z-index:999999;display:none;overscroll-behavior:none;";
    } else {
        // ДЕСКТОП СТИЛЬ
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
        if(box.style.display === 'none') {
            box.style.display = 'block';
            if (!frame.src || frame.src === '') frame.src = url;
        } else {
            box.style.display = 'none';
        }
    };
})();
<\/script>`;
    document.getElementById('codeWidget').value = widgetCode;
    document.getElementById('modalWidget').classList.add('active');
}
function closeModal(id) { document.getElementById(id).classList.remove('active'); }
document.getElementById('importForm').addEventListener('submit', async function(e) {
    e.preventDefault(); const btn = this.querySelector('button'); const originalText = btn.innerText; btn.innerText = 'ЗАГРУЗКА...'; btn.disabled = true;
    try { const formData = new FormData(this); formData.append('action', 'import'); const res = await fetch('api.php', { method: 'POST', body: formData }); const data = await res.json(); Swal.fire('Отчет', data.message, 'success').then(() => location.reload()); } catch(e) { Swal.fire('Ошибка', 'Не удалось загрузить файлы', 'error'); }
    btn.innerText = originalText; btn.disabled = false;
});
</script>
</body>
</html>