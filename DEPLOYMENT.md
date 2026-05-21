# Инструкция по развёртыванию — botsecrets.ru SaaS Platform

## Содержание

1. [Обзор архитектуры](#1-обзор-архитектуры)
2. [Требования к серверу](#2-требования-к-серверу)
3. [Установка Docker и Qdrant](#3-установка-docker-и-qdrant)
4. [Настройка MySQL](#4-настройка-mysql)
5. [Развёртывание PHP-приложения](#5-развёртывание-php-приложения)
6. [Настройка PayAnyWay (биллинг)](#6-настройка-payanyway-биллинг)
7. [Настройка cron-задач](#7-настройка-cron-задач)
8. [Конфигурация ISPmanager](#8-конфигурация-ispmanager)
9. [Описание файлов и архитектуры](#9-описание-файлов-и-архитектуры)
10. [FAQ / Устранение неполадок](#10-faq--устранение-неполадок)

---

## 1. Обзор архитектуры

```
┌──────────────────────────────────────────────────────────┐
│                    botsecrets.ru                          │
│                                                          │
│  ┌─────────────┐    ┌──────────────┐    ┌─────────────┐ │
│  │   index.php  │    │  panel/      │    │  billing/   │ │
│  │  (виджет +   │    │  api.php     │    │  init_      │ │
│  │   админка)   │    │  config.php  │    │  payment    │ │
│  │             │    │  index.php   │    │  callback   │ │
│  └──────┬──────┘    └──────┬───────┘    └──────┬──────┘ │
│         │                  │                    │        │
│         ▼                  ▼                    ▼        │
│  ┌─────────────────────────────────────────────────────┐ │
│  │              MySQL (PDO, InnoDB)                     │ │
│  │  users │ ai_category_settings │ ai_knowledge_base   │ │
│  │  ai_memory │ pending_memory │ payment_transactions  │ │
│  │  token_usage │ qdrant_sync_log                      │ │
│  └──────────────────────┬──────────────────────────────┘ │
│                         │                                │
│  ┌──────────────────────▼──────────────────────────────┐ │
│  │            Qdrant (Docker, порт 6333)               │ │
│  │         Коллекция: ai_knowledge                     │ │
│  │         Векторы: 1536 dim, Cosine                   │ │
│  └─────────────────────────────────────────────────────┘ │
│                                                          │
│  ┌─────────────────────────────────────────────────────┐ │
│  │        cron_judge.php (каждые 5 мин)                │ │
│  │        LLM-as-a-Judge: pending → approved/rejected  │ │
│  └─────────────────────────────────────────────────────┘ │
│                                                          │
│  ┌─────────────────────────────────────────────────────┐ │
│  │            DeepSeek API (с фоллбэком)               │ │
│  │        deepseek-v4 → deepseek-chat                  │ │
│  └─────────────────────────────────────────────────────┘ │
└──────────────────────────────────────────────────────────┘
```

## 2. Требования к серверу

| Компонент | Минимум | Рекомендовано |
|-----------|---------|---------------|
| ОС | Ubuntu 22.04 LTS | Ubuntu 22.04 LTS |
| PHP | 8.1+ | 8.2+ |
| MySQL/MariaDB | 10.6+ | 10.6+ |
| Docker | 20.10+ | 24.0+ |
| RAM | 2 GB | 4 GB |
| Диск | 20 GB | 50 GB SSD |

**PHP-расширения:** `pdo`, `pdo_mysql`, `curl`, `zip`, `mbstring`, `json`, `gd`

## 3. Установка Docker и Qdrant

### 3.1. Установка Docker

```bash
# Обновляем систему
sudo apt-get update && sudo apt-get upgrade -y

# Устанавливаем Docker
curl -fsSL https://get.docker.com | sh
sudo usermod -aG docker $USER

# Устанавливаем Docker Compose
sudo apt-get install docker-compose-plugin -y
```

### 3.2. Запуск Qdrant

```bash
# Переходим в директорию проекта
cd /var/www/botsecrets.ru

# Запускаем Qdrant через docker-compose
docker compose up -d

# Проверяем статус
docker compose ps
curl http://localhost:6333/collections
```

Qdrant будет доступен на `http://localhost:6333`. REST API используется для поиска и вставки векторов.

### 3.3. Проверка работоспособности Qdrant

```bash
# Должен вернуть JSON с пустым списком коллекций
curl -s http://localhost:6333/collections | python3 -m json.tool
```

## 4. Настройка MySQL

### 4.1. Выполнение миграций

```bash
# Если БД уже существует — выполняем ALTER-миграцию
mysql -u airag -p airag < migrations/001_saas_multitenant.sql
```

**Важно:** Миграция также автоматически выполняется при первом запуске `config.php` через `CREATE TABLE IF NOT EXISTS`. Скрипт миграции нужен для обновления существующих таблиц (добавление `user_id`, смена движка на InnoDB).

### 4.2. Создание администратора

После миграции в таблице `users` появится пользователь `admin` с ID=1. Обновите его пароль:

```sql
UPDATE users SET password_hash = '$2y$10$...' WHERE id = 1;
-- Или через PHP:
-- echo password_hash('ваш_пароль', PASSWORD_BCRYPT);
```

### 4.3. Проверка таблиц

```sql
SHOW TABLES;
-- Должно быть: users, ai_category_settings, ai_knowledge_base,
-- ai_memory, pending_memory, payment_transactions,
-- token_usage, qdrant_sync_log
```

## 5. Развёртывание PHP-приложения

### 5.1. Структура файлов на сервере

```
/var/www/botsecrets.ru/
├── index.php                  # Главный файл (виджет + админка)
├── test.php                   # Тестовая версия
├── docker-compose.yml         # Qdrant
├── cron_judge.php             # LLM-судья (крон)
├── panel/
│   ├── config.php             # Конфигурация (PDO, биллинг, Qdrant)
│   ├── api.php                # API бэкенд (мультитенант + RAG + фоллбэк)
│   └── index.php              # Админ-панель
├── billing/
│   ├── init_payment.php       # Инициализация платежа
│   ├── callback.php           # Callback от PayAnyWay
│   └── logs/                  # Логи платежей (создаётся автоматически)
└── migrations/
    └── 001_saas_multitenant.sql
```

### 5.2. Настройка переменных окружения

Создайте файл `.env` в корне проекта или установите переменные в конфигурации веб-сервера:

```bash
# Обязательные
export DB_HOST=localhost
export DB_USER=airag
export DB_PASS=ваш_пароль_бд
export DB_NAME=airag
export DEEPSEEK_KEY=sk-ваш_ключ_deepseek

# PayAnyWay
export MNT_ID=ваш_mnt_id
export MNT_DAT_KEY=ваш_секретный_ключ
export MNT_TEST_MODE=0          # 0 для продакшена, 1 для тестов
export MNT_PAY_URL=https://www.payanyway.ru/assistant.htm

# Биллинг
export USD_TO_RUB_RATE=90.0
export MARGIN_MULTIPLIER=1.5

# Qdrant (если не на localhost)
export QDRANT_HOST=http://localhost
export QDRANT_PORT=6333
```

### 5.3. Права на файлы

```bash
sudo chown -R www-data:www-data /var/www/botsecrets.ru
sudo chmod -R 755 /var/www/botsecrets.ru
sudo chmod -R 770 /var/www/botsecrets.ru/billing/logs
```

## 6. Настройка PayAnyWay (биллинг)

### 6.1. Как работает биллинг

1. **Пополнение:** Пользователь нажимает «Пополнить», фронтенд вызывает `billing/init_payment.php` с суммой и `user_id`.
2. **Перенаправление:** Скрипт генерирует `transaction_id` с префиксом `bot_`, формирует подпись и возвращает ссылку на оплату.
3. **Оплата:** Пользователь платит через PayAnyWay.
4. **Callback:** PayAnyWay (через ваш центральный роутер) отправляет POST на `billing/callback.php`.
5. **Зачисление:** Callback верифицирует подпись и атомарно зачисляет рубли на баланс.

### 6.2. Формулы подписей

**Исходящая подпись (init_payment):**
```
md5($mnt_id . $transactionId . $amount . $currency . $test_mode . $mnt_dat_key)
```

**Входящая подпись (callback):**
```
md5($mnt_id . $mnt_transaction_id . $mnt_operation_id . $mnt_amount . $mnt_currency . $mnt_test_mode . $mnt_dat_key)
```

### 6.3. Настройка в PayAnyWay

В личном кабинете PayAnyWay укажите URL обратного вызова:
```
https://botsecrets.ru/billing/callback.php
```

### 6.4. Расчёт стоимости токенов

Формула списания за один API-запрос:
```
cost_rub = (input_tokens × 0.000014 + output_tokens × 0.000028) × USD_TO_RUB_RATE × MARGIN_MULTIPLIER
```

Примерная стоимость пакетов:
| Пакет | Цена (RUB) | ~Токенов |
|-------|-----------|----------|
| Базовый | 500 | ~1 000 000 |
| Стандарт | 3 000 | ~7 000 000 |
| Премиум | 9 000 | ~30 000 000 |

## 7. Настройка cron-задач

### 7.1. LLM-as-a-Judge (cron_judge.php)

```bash
# Открываем crontab
crontab -e

# Добавляем задачу: запуск каждые 5 минут
*/5 * * * * /usr/bin/php /var/www/botsecrets.ru/cron_judge.php >> /var/log/cron_judge.log 2>&1
```

### 7.2. Что делает cron_judge

1. Выбирает записи из `pending_memory` со статусом `pending`.
2. Берёт контекст из базы знаний пользователя.
3. Отправляет на проверку в DeepSeek (LLM-судья).
4. **Если approved:** переносит в `ai_memory` + генерирует эмбеддинг + вставляет в Qdrant.
5. **Если rejected:** помечает запись с комментарием.

## 8. Конфигурация ISPmanager

### 8.1. Создание домена

1. Откройте ISPmanager → **WWW-домены** → **Создать**
2. Имя: `botsecrets.ru`
3. Корневая директория: `/var/www/botsecrets.ru`
4. PHP: `8.2` (CGI или FPM)

### 8.2. Настройка PHP

В ISPmanager → **PHP** → **Настройка PHP для домена**:

```ini
upload_max_filesize = 512M
post_max_size = 512M
max_file_uploads = 500
memory_limit = 2048M
max_execution_time = 600
```

### 8.3. SSL-сертификат

1. ISPmanager → **SSL-сертификаты** → **Let's Encrypt**
2. Выбрать домен `botsecrets.ru`
3. Нажать «Выпустить»

### 8.4. Настройка Nginx (через ISPmanager)

Если нужно — добавьте в пользовательские директивы Nginx:

```nginx
location /billing/callback.php {
    # Разрешаем только POST от PayAnyWay
    limit_except POST { deny all; }
}

location /billing/logs/ {
    deny all;
}
```

## 9. Описание файлов и архитектуры

### panel/config.php — Ядро системы

- **PDO-подключение** к MySQL (вместо mysqli).
- **Автомиграции**: при первом запуске создаёт все 8 таблиц.
- **Биллинг-функции**: `getUserBalance()`, `deductBalance()`, `addBalance()`, `calculateCostRub()`.
- **Qdrant-функции**: `qdrantRequest()`, `ensureQdrantCollection()`, `getEmbedding()`, `searchQdrant()`, `upsertQdrantPoint()`.
- Все настройки читаются из переменных окружения с fallback на значения по умолчанию.

### panel/api.php — API бэкенд

**Ключевые изменения:**

1. **Мультитенантность:** Все запросы привязаны к `user_id`. Функция `resolveUserId()` определяет пользователя по категории.
2. **Проверка баланса:** Перед каждым API-запросом проверяется `balance > 0`. Если баланс ≤ 0 — возвращается ошибка `402`.
3. **Расчёт стоимости:** После ответа от DeepSeek рассчитывается стоимость по формуле и атомарно списывается.
4. **Фоллбэк моделей:** Массив `DEEPSEEK_MODELS = ['deepseek-v4', 'deepseek-chat']`. Если первая модель вернула ошибку (404, 429, 500) — автоматический переход на следующую.
5. **Hybrid Search:** Объединяет семантические результаты из Qdrant с точными совпадениями из MySQL FULLTEXT.
6. **AI Safety:** Ответы сохраняются в `pending_memory` вместо `ai_memory`.
7. **Чанкинг файлов (Step 5):** При загрузке файлы разбиваются на семантические чанки по 500-1000 символов. Для каждого чанка генерируется эмбеддинг и сохраняется в Qdrant.

### billing/init_payment.php

- Принимает `user_id` и `amount`.
- Генерирует `transaction_id` с префиксом `bot_`.
- Формирует подпись по формуле: `md5(mnt_id + transactionId + amount + currency + test_mode + mnt_dat_key)`.
- Сохраняет транзакцию в `payment_transactions`.
- Возвращает JSON с платёжной ссылкой.

### billing/callback.php

- Принимает POST от центрального платёжного роутера.
- Извлекает `MNT_TRANSACTION_ID` (с префиксом `bot_`).
- Верифицирует подпись: `md5(mnt_id + transaction_id + operation_id + amount + currency + test_mode + mnt_dat_key)`.
- Атомарно зачисляет рубли на баланс пользователя (транзакция MySQL).
- Идемпотентен: повторный callback для завершённой транзакции возвращает `SUCCESS`.
- Логирует все входящие запросы в `billing/logs/`.

### cron_judge.php

- Запускается кроном каждые 5 минут.
- Обрабатывает до 10 записей за раз (BATCH_SIZE).
- Использует DeepSeek как LLM-судью для проверки качества ответов.
- Approved → `ai_memory` + Qdrant embedding.
- Rejected → помечает с комментарием судьи.

### docker-compose.yml

- Запускает Qdrant на портах 6333 (REST) и 6334 (gRPC).
- Данные хранятся в Docker volume `qdrant_data`.
- Ограничение памяти: 512 MB.

## 10. FAQ / Устранение неполадок

### Qdrant не запускается

```bash
# Проверяем логи
docker compose logs qdrant

# Перезапускаем
docker compose restart qdrant
```

### Ошибка «Недостаточно средств»

Пополните баланс пользователя:

```sql
UPDATE users SET balance = balance + 500.00 WHERE id = 1;
```

### Фоллбэк моделей не работает

Проверьте логи PHP:

```bash
tail -f /var/log/php_errors.log | grep DeepSeek
```

### Эмбеддинги не генерируются

Убедитесь, что API-ключ DeepSeek поддерживает модель `text-embedding-v1`. Если нет — замените на другую модель эмбеддингов в `config.php`.

### cron_judge не запускается

```bash
# Тестовый запуск
php /var/www/botsecrets.ru/cron_judge.php

# Проверка crontab
crontab -l | grep cron_judge
```

---

## Итоговая сводка

| Компонент | Файл | Статус |
|-----------|------|--------|
| Мультитенантность | config.php, api.php | ✓ Реализовано |
| Биллинг (баланс + списание) | config.php, api.php | ✓ Реализовано |
| PayAnyWay webhook | billing/callback.php | ✓ Реализовано |
| PayAnyWay init | billing/init_payment.php | ✓ Реализовано |
| Фоллбэк моделей | api.php | ✓ Реализовано |
| Hybrid Search (Qdrant + MySQL) | api.php, config.php | ✓ Реализовано |
| LLM-as-a-Judge | cron_judge.php | ✓ Реализовано |
| Чанкинг + эмбеддинги | api.php | ✓ Реализовано |
| SQL миграции | migrations/001_saas_multitenant.sql | ✓ Реализовано |
| Docker (Qdrant) | docker-compose.yml | ✓ Реализовано |
