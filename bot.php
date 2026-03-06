<?php
ob_start();
error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Tashkent');
session_start();

// Session o'zgaruvchilarini boshlang'ich holatga keltirish
if (!isset($_SESSION['selected_subscription'])) {
$_SESSION['selected_subscription'] = null;
$_SESSION['subscription_price'] = null;
$_SESSION['selected_card_id'] = null;
$_SESSION['selected_promo'] = null;
}

define("BOT_TOKEN", 'BOT_TOKENI'); // BU_YERGA_HAQIQIY_BOT_TOKENINI_YOZING
$admin = ["1771131509", "7821038189"]; // Adminlarning telegram chat ID

function setupDefaultAdmins($connect) {
global $admin;

foreach ($admin as $admin_id) {
$check = safeQuery($connect, 
"SELECT id FROM users WHERE user_id = ?", 
[$admin_id]);
if (mysqli_num_rows($check) == 0) {
safeQuery($connect, 
"INSERT INTO users (user_id, 
full_name, username, qabul, is_admin) 
VALUES (?, 'Bosh Admin', 
'admin', '✅', 1)",   // ← is_admin = 1
[$admin_id]
);
} else {
safeQuery($connect, 
"UPDATE users SET is_admin = 1 WHERE user_id = ?",   // ← is_admin = 1
[$admin_id]
);
}

$check_admin = safeQuery($connect, 
"SELECT id FROM admins WHERE user_id = ?", 
[$admin_id]);
if (mysqli_num_rows($check_admin) == 0) {
safeQuery($connect, 
"INSERT INTO admins (user_id, added_by, role) 
VALUES (?, ?, 'super_admin')", 
[$admin_id, $admin_id]
);
}
}
}


// Fayl tizimi
$dirs = ['data', 'payments', 'logs', 'broadcasts'];
foreach ($dirs as $dir) {
if (!file_exists($dir)) mkdir($dir, 0777, true);
}
// MUHIM: SQL ulanishni BOSHIDA chaqirish
require "sql.php";
// Endi $connect mavjud
setupDefaultAdmins($connect);
// ==================== ASOSIY FUNKSIYALAR ====================
function bot($method, $datas = []) {
$url = "https://api.telegram.org/bot" . BOT_TOKEN . "/" . $method;
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $datas);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);
$res = curl_exec($ch);

if (curl_error($ch)) {
file_put_contents("logs/curl_errors.txt", 
date('Y-m-d H:i:s') . " - " . 
curl_error($ch) . PHP_EOL, FILE_APPEND);
}

curl_close($ch);
return json_decode($res, true);
}

function getSetting($connect, 
$key, $default = '') {
$result = safeQuery($connect, 
"SELECT setting_value 
FROM settings WHERE setting_key = ?", 
[$key]);
if ($row = mysqli_fetch_assoc($result)) {
return $row['setting_value'];
}
return $default;
}

function updateSetting($connect, $key, $value) {
safeQuery($connect, "INSERT INTO settings 
(setting_key, setting_value) VALUES (?, ?) 
ON DUPLICATE KEY UPDATE setting_value = ?, 
updated_at = NOW()", [$key, $value, $value]);
}

function getUser($connect, $user_id) {
$result = safeQuery($connect, 
"SELECT * FROM users WHERE user_id = ?", 
[$user_id]);
if ($row = mysqli_fetch_assoc($result)) {
return $row;
}
return null;
}

function getSubscription($connect, $user_id) {
$result = safeQuery($connect, 
"SELECT * FROM subscriptions WHERE user_id = ?", 
[$user_id]);
if ($row = mysqli_fetch_assoc($result)) {
return $row;
}
return null;
}

function getSubscriptionPrice($connect, 
$type) {
$result = safeQuery($connect, 
"SELECT price FROM subscription_prices 
WHERE subscription_type = ? AND is_active = 1", 
[$type]);
if ($row = mysqli_fetch_assoc($result)) {
return $row['price'];
}
return 0;
}

function formatPrice($price) {
return number_format($price, 0, ',', ' ') . " so'm";
}

function createSubscription
(
$connect, $user_id, 
$type = '1oylik', $days = 30) {
$end_date = date('Y-m-d H:i:s', 
strtotime("+$days days"));
$code = rand(100000, 999999);

safeQuery($connect, 
"INSERT INTO subscriptions (user_id, 
type, start_date, end_date, 
days_left, security_code, status) 
VALUES (?, ?, NOW(), ?, ?, ?, 'active') 
ON DUPLICATE KEY UPDATE type = ?, 
start_date = NOW(), end_date = ?, 
days_left = ?, security_code = ?, 
status = 'active', updated_at = NOW()", 
[$user_id, $type, $end_date, $days, 
$code, $type, $end_date, $days, $code]);

return $code;
}

function getPaymentCards($connect, 
$type = null) {
$sql = "SELECT * FROM payment_cards 
WHERE is_active = 1";
$params = [];
if ($type) {
$sql .= " AND card_type = ?";
$params[] = $type;
}
$sql .= " ORDER BY sort_order";

$result = safeQuery($connect, $sql, $params);
$cards = [];
while ($row = mysqli_fetch_assoc($result)) {
$cards[] = $row;
}
return $cards;
}

function getMandatoryChannels($connect) {
$result = safeQuery($connect, 
"SELECT * FROM mandatory_channels WHERE status = 'active' 
ORDER BY sort_order", 
[]);
$channels = [];
while ($row = mysqli_fetch_assoc($result)) {
$channels[] = $row;
}
return $channels;
}

function checkPromoCode($connect, $code, $user_id) {
// Promokod mavjudligini tekshirish
$result = safeQuery($connect, 
"SELECT * FROM promocodes WHERE code = ? 
AND is_active = 1 
AND (valid_until IS 
NULL OR valid_until >= CURDATE()) 
AND (max_uses = 0 
OR used_count < max_uses)", 
[$code]
);

if ($promo = mysqli_fetch_assoc($result)) {
// Foydalanuvchi allaqachon foydalanganmi?
$used = safeQuery($connect, 
"SELECT id FROM user_promo_usage 
WHERE user_id = ? 
AND promocode_id = ?", 
[$user_id, $promo['id']]
);

if (mysqli_num_rows($used) == 0) {
return $promo;
    }
    }
    return null;
    }

    function usePromoCode($connect, $promo_id, $user_id) {
    // Foydalanuvchi usage ni qo'shish
    safeQuery($connect, 
    "INSERT INTO user_promo_usage (user_id, promocode_id) VALUES (?, ?)", 
    [$user_id, $promo_id]
    );

    // Promokod hisoblagichini oshirish
    safeQuery($connect, 
    "UPDATE promocodes SET used_count = used_count + 1 WHERE id = ?", 
    [$promo_id]
    );
    }

    // ==================== ADMINNING TUGMALARI ====================
    $admin_main_panel = json_encode([
    'inline_keyboard' => [
    [['text' => "📊 Statistika", 'callback_data' => 'admin_stats'], ['text' => "👥 Foydalanuvchilar", 'callback_data' => 'admin_users']],
    [['text' => "💰 To'lovlar", 'callback_data' => 'admin_payments'], ['text' => "🎟 Promokodlar", 'callback_data' => 'admin_promos']],
    [['text' => "⚙️ Sozlamalar", 'callback_data' => 'admin_settings'], ['text' => "📢 Majburiy obuna", 'callback_data' => 'admin_channels']],
    [['text' => "✉️ Xabar yuborish", 'callback_data' => 'admin_broadcast'], ['text' => "🔍 Foydalanuvchi qidirish", 'callback_data' => 'admin_search']],
    [['text' => "💳 Kartalar", 'callback_data' => 'admin_cards'], ['text' => "📈 Narxlar", 'callback_data' => 'admin_prices']],
    [['text' => "✅ Aktiv obunachilar", 'callback_data' => 'admin_active'], ['text' => "⏰ Muddati tugovchilar", 'callback_data' => 'admin_expiring']],
    [['text' => "💎 VIP boshqarish", 'callback_data' => 'admin_vip'], ['text' => "📋 Oxirgi to'lovlar", 'callback_data' => 'admin_last_payments']],
    [['text' => "👮‍♂️ Adminlar", 'callback_data' => 'admin_admins'], ['text' => "❌ Yopish", 'callback_data' => 'admin_close']]
    ]
    ]);

    $admin_back_panel = json_encode([
    'inline_keyboard' => [
    [['text' => "◀️ Admin panelga qaytish", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $users_management = json_encode([
    'inline_keyboard' => [
    [['text' => "📋 Barcha foydalanuvchilar", 'callback_data' => 'users_all']],
    [['text' => "✅ Faol obunachilar", 'callback_data' => 'users_active']],
    [['text' => "⏰ Muddati tugaydigan", 'callback_data' => 'users_expiring']],
    [['text' => "💎 VIP foydalanuvchilar", 'callback_data' => 'users_vip']],
    [['text' => "⛔ Bloklanganlar", 'callback_data' => 'users_blocked']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $payments_management = json_encode([
    'inline_keyboard' => [
    [['text' => "⏳ Kutilayotgan to'lovlar", 'callback_data' => 'payments_pending']],
    [['text' => "✅ Tasdiqlanganlar", 'callback_data' => 'payments_approved']],
    [['text' => "❌ Rad etilganlar", 'callback_data' => 'payments_rejected']],
    [['text' => "📅 Bugungi to'lovlar", 'callback_data' => 'payments_today']],
    [['text' => "💰 Jami mablag'", 'callback_data' => 'payments_total']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $settings_management = json_encode([
    'inline_keyboard' => [
    [['text' => "🤖 Bot nomi", 'callback_data' => 'set_botname'], ['text' => "👋 Xush kelish", 'callback_data' => 'set_welcome']],
    [['text' => "📕 Shartlar matni", 'callback_data' => 'set_terms'], ['text' => "📢 Reklama matni", 'callback_data' => 'set_ad']],
    [['text' => "🔗 Kanal havolasi", 'callback_data' => 'set_channel_link'], ['text' => "🆔 Kanal ID", 'callback_data' => 'set_channel_id']],
    [['text' => "💬 To'lov ko'rsatmasi", 'callback_data' => 'set_payment_info'], ['text' => "⚙️ Bot holati", 'callback_data' => 'set_bot_status']],
    [['text' => "📱 Bog'lanish ma'lumoti", 'callback_data' => 'set_contact'], ['text' => "ℹ️ Qo'shimcha ma'lumot", 'callback_data' => 'set_extra']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $channels_management = json_encode([
    'inline_keyboard' => [
    [['text' => "➕ Ommaviy kanal qo'shish", 'callback_data' => 'add_public_channel']],
    [['text' => "➕ Maxfiy kanal qo'shish", 'callback_data' => 'add_private_channel']],
    [['text' => "➕ Ijtimoiy tarmoq qo'shish", 'callback_data' => 'add_social_channel']],
    [['text' => "📋 Kanallar ro'yxati", 'callback_data' => 'channels_list']],
    [['text' => "⚙️ Kanal sozlamalari", 'callback_data' => 'channels_settings']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $promocodes_management = json_encode([
    'inline_keyboard' => [
    [['text' => "➕ Yangi promokod", 'callback_data' => 'add_promo']],
    [['text' => "📋 Barcha promokodlar", 'callback_data' => 'all_promos']],
    [['text' => "✅ Faol promokodlar", 'callback_data' => 'active_promos']],
    [['text' => "❌ O'chirilgan promokodlar", 'callback_data' => 'inactive_promos']],
    [['text' => "📊 Promokod statistikasi", 'callback_data' => 'promo_stats']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $cards_management = json_encode([
    'inline_keyboard' => [
    [['text' => "➕ UZCARD qo'shish", 'callback_data' => 'add_uzcard']],
    [['text' => "➕ HUMO qo'shish", 'callback_data' => 'add_humo']],
    [['text' => "📋 Barcha kartalar", 'callback_data' => 'all_cards']],
    [['text' => "✏️ Karta tahrirlash", 'callback_data' => 'edit_card']],
    [['text' => "⚙️ Karta sozlamalari", 'callback_data' => 'cards_settings']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);

    $prices_management = json_encode([
    'inline_keyboard' => [
    [['text' => "✏️ 1 oylik narx", 'callback_data' => 'edit_price_1oylik']],
    [['text' => "✏️ 3 oylik narx", 'callback_data' => 'edit_price_3oylik']],
    [['text' => "✏️ 6 oylik narx", 'callback_data' => 'edit_price_6oylik']],
    [['text' => "📊 Narxlar statistikasi", 'callback_data' => 'prices_stats']],
    [['text' => "💲 Chegirmalar", 'callback_data' => 'discounts']],
    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
    ]
    ]);
    
    $broadcast_options = json_encode([
    'inline_keyboard' => [
        [['text' => "✅ Faol obunachilar", 'callback_data' => 'broadcast_active_manual']],
        [['text' => "❌ Faol bo'lmaganlar", 'callback_data' => 'broadcast_inactive_manual']],
        [['text' => "💎 VIP foydalanuvchilar", 'callback_data' => 'broadcast_vip_manual']],
        [['text' => "👥 Hammaga", 'callback_data' => 'broadcast_all_manual']],
        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_broadcast']]
    ]
]);

    // ==================== YANGI ADMIN FUNKSIYALARI ====================

// Admin tekshirish funksiyasi
function isAdmin($connect, $user_id) {
    $result = safeQuery($connect, "SELECT is_admin FROM users WHERE user_id = ?", [$user_id]);
    if ($row = mysqli_fetch_assoc($result)) {
        return $row['is_admin'] == 1;
    }
    return false;
}

// Admin o'chirish
function removeAdmin($connect, $target_user_id, $removed_by) {
    // Bosh adminni (o'zini) o'chirib bo'lmasligi
    if ($target_user_id == $removed_by) {
        return false;
    }
    
    // Admin statusini o'zgartirish
    safeQuery($connect, 
        "UPDATE users SET is_admin = 0 WHERE user_id = ?", 
        [$target_user_id]
    );
    
    // admins jadvalidan o'chirish
    safeQuery($connect, 
        "DELETE FROM admins WHERE user_id = ?", 
        [$target_user_id]
    );
    
    return true;
}

// Barcha adminlar ro'yxati
function getAllAdmins($connect) {
$result = safeQuery($connect, 
    "SELECT u.user_id, u.full_name, u.username, a.role, a.created_at as added_at, 
    ad.full_name as added_by_name 
    FROM users u 
    LEFT JOIN admins a ON u.user_id = a.user_id 
    LEFT JOIN users ad ON a.added_by = ad.user_id 
    WHERE u.is_admin = 1 
    ORDER BY a.created_at DESC", 
    []
);
    
    $admins = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $admins[] = $row;
    }
    return $admins;
}

// Admin soni
function countAdmins($connect) {
    $result = safeQuery($connect, "SELECT COUNT(*) as count FROM users WHERE is_admin = 1", []);
    $row = mysqli_fetch_assoc($result);
    return $row['count'];
}

// ==================== ADMIN PANEL TUGMALARI ====================

// Adminlar boshqaruvi tugmalari (xatoni tuzatish)

$admins_manage_panel_panel = json_encode([
    'inline_keyboard' => [
        [['text' => "➕ Admin qo'shish", 'callback_data' => 'admins_plus'], ['text' => "🗑 Admin o'chirish", 'callback_data' => 'admins_delete']],
        [['text' => "📜 Adminlar ro'yxati", 'callback_data' => 'admins_list'], ['text' => "⚙️ Admin sozlamalari", 'callback_data' => 'admins_settings']],
        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_panel']]   // ✅ BU TO‘G‘RI
    ]
]);

// Admin qo'shish uchun tasdiqlash tugmalari
$admin_confirm_add = json_encode([
    'inline_keyboard' => [
        [['text' => "✅ Ha, admin qilish", 'callback_data' => 'confirm_add_admin'], ['text' => "❌ Bekor qilish", 'callback_data' => 'cancel_add_admin']],
        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
    ]
]);

// Admin o'chirish uchun tasdiqlash tugmalari
$admin_confirm_remove = json_encode([
    'inline_keyboard' => [
        [['text' => "✅ Ha, o'chirish", 'callback_data' => 'confirm_remove_admin'], ['text' => "❌ Bekor qilish", 'callback_data' => 'cancel_remove_admin']],
        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
    ]
]);

// Admin sozlamalari
$admins_settings_panel = json_encode([
    'inline_keyboard' => [
        [['text' => "👑 Bosh admin huquqlari", 'callback_data' => 'admin_super_perms'], ['text' => "👮 Moderator huquqlari", 'callback_data' => 'admin_mod_perms']],
        [['text' => "📊 Admin statistikasi", 'callback_data' => 'admin_stats_full'], ['text' => "📝 Admin loglari", 'callback_data' => 'admin_logs']],
        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
    ]
]);

// ==================== TEXT MESSAGE HANDLERS ====================

// ADMIN QO'SHISH (text orqali)
if (isset($text) && $is_admin && isset($user_step) && $user_step == 'add_admin') {
    if (is_numeric($text)) {
        $target_user_id = intval($text);
        $target_user = getUser($connect, $target_user_id);
        
        if ($target_user) {
            // O'zini admin qilib qo'yishni oldini olish
            if ($target_user_id == $user_id) {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ <b>O'zizni admin qilib qo'ya olmaysiz!</b>\n\n" .
                             "<i>Boshqa foydalanuvchi ID sini kiriting.</i>",
                    'parse_mode' => 'HTML'
                ]);
            } else {
                // Admin rolini tanlash
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "👤 *Admin nomzod:* {$target_user['full_name']}\n" .
                             "🆔 *ID:* `$target_user_id`\n\n" .
                             "Admin rolini tanlang:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "👑 Bosh admin", 'callback_data' => "set_admin_role_super_$target_user_id"]],
                            [['text' => "👮 Moderator", 'callback_data' => "set_admin_role_mod_$target_user_id"]],
                            [['text' => "◀️ Bekor qilish", 'callback_data' => 'admins_plus']]
                        ]
                    ])
                ]);
            }
        } else {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "❌ <b>Foydalanuvchi topilmadi!</b>\n\n" .
                         "ID: `$text`\n" .
                         "Foydalanuvchi botda ro'yxatdan o'tmagan.",
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [['text' => "🔄 Qayta urinish", 'callback_data' => 'admins_plus']],
                        [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
                    ]
                ])
            ]);
        }
    } else {
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "❌ <b>Faqat raqam kiriting!</b>\n\n" .
                     "Foydalanuvchi ID sini kiriting (faqat raqamlar).",
            'parse_mode' => 'HTML'
        ]);
    }
    
    safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
    exit;
}

// ADMIN ROLINI TANLASH
if (strpos($callback_data, 'set_admin_role_') === 0) {
    $parts = str_replace('set_admin_role_', '', $callback_data);
    $first_underscore = strpos($parts, '_');
    if ($first_underscore !== false) {
        $role = substr($parts, 0, $first_underscore);
        $target_user_id = substr($parts, $first_underscore + 1);
    } else {
        $role = $parts;
        $target_user_id = 0;
    }
    
    if (!$target_user_id) {
        bot('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'text' => "Xatolik! Foydalanuvchi ID topilmadi.",
            'show_alert' => true
        ]);
        exit;
    }
    
    // ← MUHIM: admin qo‘shish funksiyasini chaqirish!
    $added = addAdmin($connect, $target_user_id, $user_id, $role == 'super' ? 'super_admin' : 'moderator');
    
    $role_text = $role == 'super' ? "👑 Bosh admin" : "👮 Moderator";
    
    if ($added) {
        // Yangi adminni ogohlantirish
        $target_user = getUser($connect, $target_user_id);
        $admin_name = $target_user['full_name'] ?? "Foydalanuvchi";
        
        bot('sendMessage', [
            'chat_id' => $target_user_id,
            'text' => "🎉 <b>Tabriklaymiz $admin_name!</b>\n\n" .
                     "Siz bot admini bo'ldingiz! 🎖\n" .
                     "Rolingiz: $role_text\n\n" .
                     "Admin panelga kirish uchun /panel buyrug'idan foydalaning.",
            'parse_mode' => 'HTML'
        ]);
        
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "✅ *Admin muvaffaqiyatli qo'shildi!*\n\n" .
                     "👤 *Admin:* $admin_name\n" .
                     "🆔 *ID:* `$target_user_id`\n" .
                     "🏷 *Rol:* $role_text\n\n" .
                     "Admin endi /panel buyrug'i orqali botni boshqarishi mumkin.",
            'parse_mode' => 'Markdown',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "📜 Adminlar ro'yxati", 'callback_data' => 'admins_list']],
                    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_admins']]
                ]
            ])
        ]);
    } else {
        bot('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'text' => "Xatolik! Admin qo'shib bo'lmadi.",
            'show_alert' => true
        ]);
    }
    exit;
}
    
// Admin qo'shish funksiyasi
function addAdmin($connect, $target_user_id, $added_by, $role = 'moderator') {
    // Foydalanuvchini users jadvalida borligini tekshirish
    $user_check = safeQuery($connect, "SELECT id FROM users WHERE user_id = ?", [$target_user_id]);
    if (mysqli_num_rows($user_check) == 0) {
        return false;
    }
    
    // Admin sifatida qo'shish
    safeQuery($connect, "UPDATE users SET is_admin = 1 WHERE user_id = ?", [$target_user_id]);
    
    // admins jadvaliga yozish
    safeQuery($connect, 
        "INSERT INTO admins (user_id, added_by, role, created_at) VALUES (?, ?, ?, NOW()) 
        ON DUPLICATE KEY UPDATE role = ?, updated_at = NOW()", 
        [$target_user_id, $added_by, $role, $role]
    );
    
    return true;
}


    // ==================== ASOSIY LOGIKA ====================
    $update = json_decode(file_get_contents('php://input'), true);

    if (!$update) {
    exit;
    }

    // Message qismi
    if (isset($update['message'])) {
    $message = $update['message'];
    $chat_id = $message['chat']['id'];
    $message_id = $message['message_id'];
    $text = $message['text'] ?? '';
    $user_id = $message['from']['id'];
    $first_name = $message['from']['first_name'] ?? '';
    $last_name = $message['from']['last_name'] ?? '';
    $username = $message['from']['username'] ?? '';
    $full_name = trim($first_name . ' ' . $last_name);
    $is_admin = isAdmin($connect, $user_id);
        
        // Foydalanuvchini yaratish/yangilash
        $user = getUser($connect, $user_id);
        if (!$user) {
            safeQuery($connect, 
                "INSERT IGNORE INTO users (user_id, full_name, username, created_at) 
                VALUES (?, ?, ?, NOW())", 
                [$user_id, $full_name, $username]
            );
            $user = ['step' => 'none'];
        }
        
        $user_step = $user['step'] ?? 'none';
    }

    // Callback query qismi
    if (isset($update['callback_query'])) {
        $callback = $update['callback_query'];
        $callback_id = $callback['id'];
        $callback_data = $callback['data'];
        $chat_id = $callback['message']['chat']['id'];
        $message_id = $callback['message']['message_id'];
        $user_id = $callback['from']['id'];
        $first_name = $callback['from']['first_name'] ?? '';
        $username = $callback['from']['username'] ?? '';
        $is_admin = isAdmin($connect, $user_id);
        
        $user = getUser($connect, $user_id);
        
        // Callback query javobini yopish
        bot('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'text' => ''
        ]);

        // ==================== CALLBACK QUERY HANDLERLAR ====================

// ADMINLAR BOSHQARUVI (asosiy sahifa)
if ($callback_data == 'admin_admins') {
    $admin_count = countAdmins($connect);
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "👑 *Adminlar boshqaruvi*\n\n" .
                 "Jami adminlar: $admin_count ta\n\n" .
                 "⬇️ *Boshqarish imkoniyatlari:*\n" .
                 "• Yangi admin qo'shish\n" .
                 "• Mavjud adminni o'chirish\n" .
                 "• Adminlar ro'yxatini ko'rish\n" .
                 "• Admin huquqlarini sozlash",
        'parse_mode' => 'Markdown',
        'reply_markup' => $admins_manage_panel_panel
    ]);
    exit;
}

// PANELDAN CHIQISH
if ($callback_data == 'admin_close') {
    bot('deleteMessage', [
        'chat_id' => $chat_id,
        'message_id' => $message_id
    ]);
    
    bot('sendMessage', [
        'chat_id' => $chat_id,
        'text' => "✅ <b>Admin panel yopildi!</b>\n\n" .
                 "Qayta kirish uchun /panel buyrug'idan foydalaning.",
        'parse_mode' => 'HTML'
    ]);
    exit;
}

// ADMIN PANELGA QAYTISH
if ($callback_data == 'admin_panel') {
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "👨‍💼 <b>Admin paneli:</b>\n\n<i>Quyidagi funksiyalardan foydalaning:</i>",
        'parse_mode' => 'HTML',
        'reply_markup' => $admin_main_panel
    ]);
    exit;
}

// ADMIN STATISTIKA
if ($callback_data == 'admin_stats') {
    // statistika kodi
    // ... (sizning mavjud admin_stats kodingiz)
    exit;
}

// FOYDALANUVCHILAR BOSHQARUVI
if ($callback_data == 'admin_users') {
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "👥 <b>Foydalanuvchilar boshqaruvi:</b>\n\nKerakli bo'limni tanlang:",
        'parse_mode' => 'HTML',
        'reply_markup' => $users_management
    ]);
    exit;
}

// SOZLAMALAR BOSHQARUVI
if ($callback_data == 'admin_settings') {
    $bot_name = getSetting($connect, 'bot_name', 'VIP Obuna Bot');
    $channel_link = getSetting($connect, 'channel_link', 'https://t.me/test_kanal');
    $channel_id = getSetting($connect, 'channel_id', '-1001234567890');
    $bot_status = getSetting($connect, 'bot_status', 'active');
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "⚙️ *Bot sozlamalari:*\n\n" .
                "🤖 *Bot nomi:* $bot_name\n" .
                "🔗 *Kanal havolasi:* $channel_link\n" .
                "🆔 *Kanal ID:* $channel_id\n" .
                "⚡ *Bot holati:* " . ($bot_status == 'active' ? "✅ Faol" : "⛔ Nofaol") . "\n\n" .
                "Kerakli sozlamani tanlang:",
        'parse_mode' => 'Markdown',
        'reply_markup' => $settings_management
    ]);
    exit;
}

// TO'LOVLAR BOSHQARUVI
if ($callback_data == 'admin_payments') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "💰 *To'lovlar boshqaruvi:*\n\nKerakli bo'limni tanlang:",
'parse_mode' => 'HTML',
'reply_markup' => $payments_management
]);
exit;
}

// PROMOKODLAR BOSHQARUVI
if ($callback_data == 'admin_promos') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "🎟 *Promokodlar boshqaruvi:*\n\n*Kerakli bo'limni tanlang:*",
'parse_mode' => 'Markdown',
'reply_markup' => $promocodes_management
]);
exit;
}

// MAJBURIY OBUNA KANALLARI
if ($callback_data == 'admin_channels') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "📢 *Majburiy obuna kanallari:*\n\n" .
"Quyidagi kanal turlarini qo'shishingiz mumkin:\n" .
"• Ommaviy kanal (@username)\n" .
"• Maxfiy kanal (so'rovli kanal)\n" .
"• Ijtimoiy tarmoq (havola)\n\n" .
"Kerakli bo'limni tanlang:",
'parse_mode' => 'Markdown',
'reply_markup' => $channels_management
]);
exit;
}

            // XABAR YUBORISH
            if ($callback_data == 'admin_broadcast') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✉️ *Xabar yuborish:*\n\n" .
                            "Xabar matnini kiriting. Xabar quyidagi auditoriyalarga yuborilishi mumkin:\n\n" .
                            "✅ *Faol obunachilar* - Faol obunasi bor foydalanuvchilar\n" .
                            "❌ *Faol bo'lmaganlar* - Obunasi yo'q foydalanuvchilar\n" .
                            "💎 *VIP foydalanuvchilar* - VIP statusidagi foydalanuvchilar\n" .
                            "👥 *Hammaga* - Barcha foydalanuvchilar\n\n" .
                            "Xabar matnini kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'send_broadcast' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // FOYDALANUVCHI QIDIRISH
            if ($callback_data == 'admin_search') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "🔍 *Foydalanuvchi qidirish:*\n\n" .
                   "Qidirish parametrlarini kiriting:\n" .
                   "• Foydalanuvchi ID si\n" .
                   "• Ism yoki familiya\n" .
                   "• Telegram username'i\n\n" .
                   "Qidiruv so'zini kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'search_user' WHERE user_id = ?", [$user_id]);
                exit;
            }

            // KARTALAR BOSHQARUVI
            if ($callback_data == 'admin_cards') {
                $uzcards = getPaymentCards($connect, 'UZCARD');
                $humos = getPaymentCards($connect, 'HUMO');
                
                $cards_text = "💳 *To'lov kartalari:*\n\n";
                $cards_text .= "🔵 *UZCARD kartalari:*\n";
                
                if (empty($uzcards)) {
                    $cards_text .= "   Hozircha karta qo'shilmagan\n";
                } else {
                    foreach ($uzcards as $card) {
                        $last4 = substr($card['card_number'], -4);
                        $cards_text .= "   • `**** {$last4}`\n";
                        $cards_text .= "     👤 {$card['card_owner']}\n";
                        $cards_text .= "     🏦 {$card['bank_name']}\n";
                        $cards_text .= "     📱 {$card['phone_number']}\n\n";
                    }
                }
                
                $cards_text .= "🔴 *HUMO kartalari:*\n";
                if (empty($humos)) {
                    $cards_text .= "   Hozircha karta qo'shilmagan\n";
                } else {
                    foreach ($humos as $card) {
                        $last4 = substr($card['card_number'], -4);
                        $cards_text .= "   • `**** {$last4}`\n";
                        $cards_text .= "     👤 {$card['card_owner']}\n";
                        $cards_text .= "     🏦 {$card['bank_name']}\n";
                        $cards_text .= "     📱 {$card['phone_number']}\n\n";
                    }
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $cards_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $cards_management
                ]);
                exit;
            }

            // NARXLAR BOSHQARUVI
            if ($callback_data == 'admin_prices') {
                $result = safeQuery($connect, 
                    "SELECT * FROM subscription_prices WHERE is_active = 1 ORDER BY duration_days", 
                    []
                );
                
                $prices_text = "📈 *Obuna narxlari:*\n\n";
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $prices_text .= "🔹 *" . ucfirst($row['subscription_type']) . "*\n";
                    $prices_text .= "   📅 Muddati: " . $row['duration_days'] . " kun\n";
                    $prices_text .= "   💰 Narxi: " . formatPrice($row['price']) . "\n";
                    
                    if ($row['discount_price'] && $row['discount_price'] < $row['price']) {
                        $prices_text .= "   💲 Chegirmali: " . formatPrice($row['discount_price']) . "\n";
                        $discount = round((($row['price'] - $row['discount_price']) / $row['price']) * 100);
                        $prices_text .= "   📉 Chegirma: $discount%\n";
                    }
                    $prices_text .= "\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $prices_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $prices_management
                ]);
                exit;
            }

            // AKTIV OBUNACHILAR
            if ($callback_data == 'admin_active') {
                $result = safeQuery($connect, 
                    "SELECT s.*, u.full_name, u.username FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.status='active' ORDER BY s.days_left ASC LIMIT 30", 
                    []
                );
                
                $active_text = "✅ *Faol obunachilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $vip_icon = $row['is_vip'] ? "💎" : "";
                    $active_text .= "$count. $vip_icon ID: `{$row['user_id']}`\n";
                    $active_text .= "   👤 {$row['full_name']}\n";
                    $active_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $active_text .= "   📅 Qolgan kunlar: {$row['days_left']} kun\n";
                    $active_text .= "   🏷 Turi: {$row['type']}\n";
                    $active_text .= "   🔑 Kod: `{$row['security_code']}`\n\n";
                }
                
                if ($count == 0) {
                    $active_text .= "Faol obunachilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $active_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                     'inline_keyboard' => [
                     [['text' => "📥 CSV yuklash", 'callback_data' => 'export_active_csv']],
                     [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                        ]
                    ])
                ]);
                exit;
            }

            // MUDDATI TUGOVCHILAR
            if ($callback_data == 'admin_expiring') {
                $result = safeQuery($connect, 
                    "SELECT s.*, u.full_name, u.username FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.status='active' AND s.days_left <= 7 ORDER BY s.days_left ASC LIMIT 30", 
                    []
                );
                
                $expiring_text = "⏰ *Muddati yaqinlashgan obunachilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $expiring_text .= "$count. ID: `{$row['user_id']}`\n";
                    $expiring_text .= "   👤 {$row['full_name']}\n";
                    $expiring_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $expiring_text .= "   ⚠️ Qolgan kunlar: {$row['days_left']} kun\n";
                    $expiring_text .= "   🏷 Turi: {$row['type']}\n\n";
                }
                
                if ($count == 0) {
                    $expiring_text .= "Muddati yaqinlashgan obunachilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $expiring_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                   'inline_keyboard' => [
                   [['text' => "📲 Xabar yuborish", 'callback_data' => 'notify_expiring']],
                   [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                        ]
                    ])
                ]);
                exit;
            }

            // VIP BOSHQARISH
            if ($callback_data == 'admin_vip') {
                $result = safeQuery($connect, 
                    "SELECT s.*, u.full_name, u.username FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.is_vip=1 ORDER BY s.vip_since DESC LIMIT 30", 
                    []
                );
                
                $vip_text = "💎 *VIP foydalanuvchilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $vip_since = $row['vip_since'] ? date('d.m.Y', strtotime($row['vip_since'])) : "Noma'lum";
                    $vip_text .= "$count. ID: `{$row['user_id']}`\n";
                    $vip_text .= "   👤 {$row['full_name']}\n";
                    $vip_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $vip_text .= "   📅 VIP dan: $vip_since\n";
                    $vip_text .= "   🔔 Obuna: " . ($row['status'] == 'active' ? "✅" : "❌") . "\n\n";
                }
                
                if ($count == 0) {
                    $vip_text .= "VIP foydalanuvchilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $vip_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                  'inline_keyboard' => [
                   [['text' => "➕ VIP qo'shish", 'callback_data' => 'add_vip']],
                   [['text' => "🗑 VIP olib tashlash", 'callback_data' => 'remove_vip']],
                   [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                        ]
                    ])
                ]);
                exit;
            }

            // OXIRGI TO'LOVLAR
            if ($callback_data == 'admin_last_payments') {
                $result = safeQuery($connect, 
                    "SELECT p.*, u.full_name, u.username FROM payments p 
                    LEFT JOIN users u ON p.user_id = u.user_id 
                    WHERE p.status='approved' ORDER BY p.id DESC LIMIT 20", 
                    []
                );
                
                $payments_text = "💰 *Oxirgi 20 ta to'lov:*\n\n";
                $count = 0;
                $total = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $total += $row['amount'];
                    $admin_name = $row['admin_id'] ? "@" . getUser($connect, $row['admin_id'])['username'] : "Noma'lum";
                    
                    $payments_text .= "$count. ID: `{$row['user_id']}`\n";
                    $payments_text .= "   👤 {$row['full_name']}\n";
                    $payments_text .= "   💰 " . formatPrice($row['amount']) . "\n";
                    $payments_text .= "   💳 " . ($row['card_type'] ?: "Noma'lum") . "\n";
                    $payments_text .= "   ✅ Admin: $admin_name\n";
                    $payments_text .= "   ⏰ " . date('H:i d.m.Y', strtotime($row['approved_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $payments_text .= "To'lovlar yo'q.\n";
                } else {
                    $payments_text .= "📊 *Jami:* " . formatPrice($total) . "\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $payments_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
                exit;
            }

// ADMIN QO'SHISH (forma)
if ($callback_data == 'admins_plus') {
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "➕ *Yangi admin qo'shish*\n\n" .
                 "Admin qilmoqchi bo'lgan foydalanuvchi ID sini kiriting:\n\n" .
                 "💡 *Maslahat:* Foydalanuvchini ID sini olish uchun /panel -> 🔍 Foydalanuvchi qidirish bo'limidan foydalanishingiz mumkin.",
        'parse_mode' => 'Markdown',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
            ]
        ])
    ]);
    
    safeQuery($connect, "UPDATE users SET step = 'add_admin' WHERE user_id = ?", [$user_id]);
    exit;
}

// ADMIN O'CHIRISH (forma) - typo tuzatilgan
if ($callback_data == 'admins_delete') {
    $admins = getAllAdmins($connect);
    
    if (empty($admins)) {
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "❌ <b>Adminlar topilmadi!</b>\n\n<i>Adminlar ro'yxati bo'sh.</i>",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "➕ Admin qo'shish", 'callback_data' => 'admins_plus']],
                    [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
                ]
            ])
        ]);
        exit;
    }
    
    $admin_text = "🗑 *Admin o'chirish*\n\n";
    $admin_text .= "O'chirmoqchi bo'lgan adminni tanlang:\n\n";
    
    $keyboard = [];
    foreach ($admins as $admin) {
        // O'zini o'chirish imkoniyati yo'q
        if ($admin['user_id'] == $user_id) continue;
        
        $admin_text .= "• ID: `{$admin['user_id']}`\n";
        $admin_text .= "  👤 {$admin['full_name']}\n";
        $admin_text .= "  🏷 {$admin['role']}\n\n";
        
        $keyboard[] = [[
            'text' => "🗑 {$admin['full_name']} (ID: {$admin['user_id']})",
            'callback_data' => "remove_admin_{$admin['user_id']}"
        ]];
    }
    
    $keyboard[] = [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']];
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $admin_text,
        'parse_mode' => 'Markdown',
        'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
    ]);
    exit;
}

// ADMINLAR RO'YXATI
if ($callback_data == 'admins_list') {
    $admins = getAllAdmins($connect);
    
    if (empty($admins)) {
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "📜 <b>Adminlar ro'yxati</b>\n\n" .
                     "<i>Hozircha adminlar mavjud emas.</i>",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "➕ Admin qo'shish", 'callback_data' => 'admins_plus']],
                    [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
                ]
            ])
        ]);
        exit;
    }
    
    $admin_text = "📜 *Adminlar ro'yxati*\n\n";
    $admin_text .= "Jami adminlar: " . count($admins) . " ta\n\n";
    
    foreach ($admins as $index => $admin) {
        $is_you = $admin['user_id'] == $user_id ? " (Siz)" : "";
        $admin_text .= ($index + 1) . ". 👤 *{$admin['full_name']}*$is_you\n";
        $admin_text .= "   🆔 ID: `{$admin['user_id']}`\n";
        $admin_text .= "   💠 Telegram: @" . ($admin['username'] ?: "yo'q") . "\n";
        $admin_text .= "   🏷 Rol: {$admin['role']}\n";
        $admin_text .= "   📅 Qo'shilgan: " . date('d.m.Y', strtotime($admin['added_at'])) . "\n";
        $admin_text .= "   👨‍💼 Qo'shgan: {$admin['added_by_name']}\n\n";
    }
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $admin_text,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "🔄 Yangilash", 'callback_data' => 'admins_list']],
                [['text' => "📥 CSV yuklash", 'callback_data' => 'export_admins_csv']],
                [['text' => "◀️ Orqaga", 'callback_data' => 'admin_admins']]
            ]
        ])
    ]);
    exit;
}

// ADMIN SOZLAMALARI
if ($callback_data == 'admins_settings') {
    $total_admins = countAdmins($connect);
    $super_admins = mysqli_fetch_assoc(safeQuery($connect, 
        "SELECT COUNT(*) as count FROM admins WHERE role = 'super_admin'", []
    ))['count'];
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "⚙️ <b>Admin sozlamalari</b>\n\n" .
                 "👥 Jami adminlar: $total_admins ta\n" .
                 "👑 Bosh adminlar: $super_admins ta\n\n" .
                 "⬇️ <b>Sozlamalar:</b>",
        'parse_mode' => 'HTML',
        'reply_markup' => $admins_settings_panel
    ]);
    exit;
}

// BOSH ADMIN HUQUQLARI
if ($callback_data == 'admin_super_perms') {
    $perms_text = "👑 <b>Bosh admin huquqlari:</b>\n\n";
    $perms_text .= "✅ <b>Barcha imkoniyatlar:</b>\n";
    $perms_text .= "• Botni to'liq boshqarish\n";
    $perms_text .= "• Boshqa adminlar qo'shish/o'chirish\n";
    $perms_text .= "• Foydalanuvchilarni bloklash/ochish\n";
    $perms_text .= "• Barcha to'lovlarni tasdiqlash\n";
    $perms_text .= "• Narxlarni o'zgartirish\n";
    $perms_text .= "• Bot sozlamalarini o'zgartirish\n";
    $perms_text .= "• Xabar yuborish (broadcast)\n\n";
    
    $perms_text .= "⚠️ <b>Cheklovlar:</b> Yo'q\n";
    $perms_text .= "💡 <b>Tavsiya:</b> Faqat ishonchli shaxslarga berish kerak!";
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $perms_text,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "◀️ Orqaga", 'callback_data' => 'admins_settings']]
            ]
        ])
    ]);
    exit;
}

// MODERATOR HUQUQLARI
if ($callback_data == 'admin_mod_perms') {
    $perms_text = "👮 <b>Moderator huquqlari:</b>\n\n";
    $perms_text .= "✅ *Ruxsat etilgan amallar:*\n";
    $perms_text .= "• To'lovlarni tasdiqlash/rad etish\n";
    $perms_text .= "• Foydalanuvchilarni ko'rish\n";
    $perms_text .= "• Statistikalarni ko'rish\n";
    $perms_text .= "• Promokodlar boshqaruvi\n";
    $perms_text .= "• Majburiy kanallar boshqaruvi\n\n";
    
    $perms_text .= "❌ <b>Ta'qiqlangan amallar:</b>\n";
    $perms_text .= "• Boshqa adminlar qo'shish/o'chirish\n";
    $perms_text .= "• Bot sozlamalarini o'zgartirish\n";
    $perms_text .= "• Narxlarni o'zgartirish\n";
    $perms_text .= "• Adminlar ro'yxatini ko'rish\n\n";
    
    $perms_text .= "💡 <b>Tavsiya:</b> Oddiy moderatorlar uchun ideal!";
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $perms_text,
        'parse_mode' => 'HTML',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "◀️ Orqaga", 'callback_data' => 'admins_settings']]
            ]
        ])
    ]);
    exit;
}

// ADMIN STATISTIKASI
if ($callback_data == 'admin_stats_full') {
    $total_admins = countAdmins($connect);
    $super_admins = mysqli_fetch_assoc(safeQuery($connect, 
        "SELECT COUNT(*) as count FROM admins WHERE role = 'super_admin'", []
    ))['count'];
    $moderators = $total_admins - $super_admins;
    
    // Oxirgi 7 kun ichida qo'shilgan adminlar
    $recent_admins = mysqli_fetch_assoc(safeQuery($connect, 
        "SELECT COUNT(*) as count FROM admins WHERE added_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)", []
    ))['count'];
    
    // Eng faol adminlar
    $active_admins_result = safeQuery($connect, 
        "SELECT a.user_id, u.full_name, COUNT(p.id) as actions_count 
        FROM admins a 
        LEFT JOIN users u ON a.user_id = u.user_id 
        LEFT JOIN payments p ON a.user_id = p.admin_id 
        WHERE p.approved_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY a.user_id 
        ORDER BY actions_count DESC 
        LIMIT 5", 
        []
    );
    
    $active_text = "";
    $rank = 1;
    while ($row = mysqli_fetch_assoc($active_admins_result)) {
        $active_text .= "$rank. {$row['full_name']} - {$row['actions_count']} ta amal\n";
        $rank++;
    }
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => "📊 *Admin statistikasi:*\n\n" .
                 "👥 *Umumiy ma'lumotlar:*\n" .
                 "• Jami adminlar: $total_admins ta\n" .
                 "• Bosh adminlar: $super_admins ta\n" .
                 "• Moderatorlar: $moderators ta\n" .
                 "• So'nggi 7 kunda: $recent_admins ta yangi\n\n" .
                 "🏆 *Eng faol adminlar (30 kun):*\n" . $active_text . "\n" .
                 "📅 *Sana:* " . date('d.m.Y H:i'),
        'parse_mode' => 'Markdown',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "🔄 Yangilash", 'callback_data' => 'admin_stats_full']],
                [['text' => "◀️ Orqaga", 'callback_data' => 'admins_settings']]
            ]
        ])
    ]);
    exit;
}

// ADMIN LOGLARI
if ($callback_data == 'admin_logs') {
    $result = safeQuery($connect, 
        "SELECT p.*, u.full_name as admin_name, us.full_name as user_name 
        FROM payments p 
        LEFT JOIN users u ON p.admin_id = u.user_id 
        LEFT JOIN users us ON p.user_id = us.user_id 
        WHERE p.admin_id IS NOT NULL 
        ORDER BY p.approved_at DESC 
        LIMIT 20", 
        []
    );
    
    $logs_text = "📝 *Admin loglari (20 ta):*\n\n";
    
    if (mysqli_num_rows($result) == 0) {
        $logs_text .= "Hozircha admin harakatlari yo'q.\n";
    } else {
        $count = 0;
        while ($row = mysqli_fetch_assoc($result)) {
            $count++;
            $action = $row['status'] == 'approved' ? "✅ Tasdiqladi" : "❌ Rad etdi";
            
            $logs_text .= "$count. *{$row['admin_name']}*\n";
            $logs_text .= "   $action: {$row['user_name']}\n";
            $logs_text .= "   💰 " . formatPrice($row['amount']) . "\n";
            $logs_text .= "   ⏰ " . date('H:i d.m.Y', strtotime($row['approved_at'])) . "\n\n";
        }
    }
    
    bot('editMessageText', [
        'chat_id' => $chat_id,
        'message_id' => $message_id,
        'text' => $logs_text,
        'parse_mode' => 'Markdown',
        'reply_markup' => json_encode([
            'inline_keyboard' => [
                [['text' => "📥 CSV yuklash", 'callback_data' => 'export_admin_logs']],
                [['text' => "◀️ Orqaga", 'callback_data' => 'admins_settings']]
            ]
        ])
    ]);
    exit;
}

// ADMIN QO'SHISH TASDIQLASH
if (strpos($callback_data, 'remove_admin_') === 0) {
    $target_admin_id = str_replace('remove_admin_', '', $callback_data);
    $admin_info = getUser($connect, $target_admin_id);
    
    if ($admin_info) {
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "⚠️ *Admin o'chirishni tasdiqlaysizmi?*\n\n" .
                     "👤 *Admin:* {$admin_info['full_name']}\n" .
                     "🆔 *ID:* `$target_admin_id`\n" .
                     "💠 *Telegram:* @" . ($admin_info['username'] ?: "yo'q") . "\n\n" .
                     "Bu admin barcha huquqlarini yo'qotadi. Jarayonni tasdiqlaysizmi?",
            'parse_mode' => 'Markdown',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [
                        ['text' => "✅ Ha, o'chirish", 'callback_data' => "confirm_remove_admin_$target_admin_id"],
                        ['text' => "❌ Bekor qilish", 'callback_data' => 'admins_delete']
                    ]
                ]
            ])
        ]);
    }
    exit;
}

// ADMIN O'CHIRISHNI TASDIQLASH
if (strpos($callback_data, 'confirm_remove_admin_') === 0) {
    $target_admin_id = str_replace('confirm_remove_admin_', '', $callback_data);
    
    $removed = removeAdmin($connect, $target_admin_id, $user_id);
    
    if ($removed) {
        // O'chirilgan adminni ogohlantirish
        $admin_info = getUser($connect, $target_admin_id);
        if ($admin_info) {
            bot('sendMessage', [
                'chat_id' => $target_admin_id,
                'text' => "⚠️ <b>Siz adminlik huquqidan mahrum qilindingiz!</b>\n\n" .
                         "Administrator sizni adminlar ro'yxatidan olib tashladi.\n" .
                         "Endi sizda admin paneliga kirish huquqi yo'q.",
                'parse_mode' => 'HTML'
            ]);
        }
        
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "✅ *Admin muvaffaqiyatli o'chirildi!*\n\n" .
                     "Admin ID: `$target_admin_id`",
            'parse_mode' => 'Markdown',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "📜 Adminlar ro'yxati", 'callback_data' => 'admins_list']],
                    [['text' => "◀️ Admin panel", 'callback_data' => 'admin_admins']]
                ]
            ])
        ]);
    } else {
        bot('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'text' => "Xatolik! O'zizni o'chira olmaysiz.",
            'show_alert' => true
        ]);
        
        bot('editMessageText', [
            'chat_id' => $chat_id,
            'message_id' => $message_id,
            'text' => "❌ <b>Xatolik yuz berdi!</b>\n\n" .
                     "<i>O'zizni adminlikdan olib tashlay olmaysiz.</i>",
            'parse_mode' => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [
                    [['text' => "◀️ Orqaga", 'callback_data' => 'admins_delete']]
                ]
            ])
        ]);
    }
    exit;
}

// ADMINLAR CSV EKSPORT
if ($callback_data == 'export_admins_csv') {
    $admins = getAllAdmins($connect);
    
    $csv_content = "ID,Ism,Username,Rol,Qo'shilgan sana,Qo'shgan admin\n";
    
    foreach ($admins as $admin) {
        $csv_content .= "{$admin['user_id']},\"{$admin['full_name']}\",@{$admin['username']},";
        $csv_content .= "{$admin['role']},";
        $csv_content .= date('d.m.Y H:i', strtotime($admin['added_at'])) . ",";
        $csv_content .= "\"{$admin['added_by_name']}\"\n";
    }
    
    $filename = "admins_" . date('Y-m-d_H-i') . ".csv";
    file_put_contents("data/$filename", $csv_content);
    
    bot('sendDocument', [
        'chat_id' => $chat_id,
        'document' => new CURLFile(realpath("data/$filename")),
        'caption' => "📥 *Adminlar ro'yxati*\n\nFayl yuklandi: $filename",
        'parse_mode' => 'Markdown'
    ]);
    
    exit;
}

// ADMIN LOGLARINI CSV EKSPORT
if ($callback_data == 'export_admin_logs') {
    $result = safeQuery($connect, 
        "SELECT p.admin_id, u.full_name as admin_name, p.user_id, us.full_name as user_name, 
        p.status, p.amount, p.approved_at 
        FROM payments p 
        LEFT JOIN users u ON p.admin_id = u.user_id 
        LEFT JOIN users us ON p.user_id = us.user_id 
        WHERE p.admin_id IS NOT NULL 
        ORDER BY p.approved_at DESC", 
        []
    );
    
    $csv_content = "Admin ID,Admin ismi,Foydalanuvchi ID,Foydalanuvchi ismi,Harakat,Summa,Vaqt\n";
    
    while ($row = mysqli_fetch_assoc($result)) {
        $action = $row['status'] == 'approved' ? "Tasdiqladi" : "Rad etdi";
        $csv_content .= "{$row['admin_id']},\"{$row['admin_name']}\",{$row['user_id']},\"{$row['user_name']}\",";
        $csv_content .= "$action," . $row['amount'] . ",";
        $csv_content .= date('d.m.Y H:i', strtotime($row['approved_at'])) . "\n";
    }
    
    $filename = "admin_logs_" . date('Y-m-d_H-i') . ".csv";
    file_put_contents("data/$filename", $csv_content);
    
    bot('sendDocument', [
        'chat_id' => $chat_id,
        'document' => new CURLFile(realpath("data/$filename")),
        'caption' => "📥 *Admin loglari*\n\nFayl yuklandi: $filename",
        'parse_mode' => 'Markdown'
    ]);
    
    exit;
}
}

    // ==================== START KOMANDASI ====================
    if (isset($text) && $text == "/start") {
        $user = getUser($connect, $chat_id);
        
        if ($user && $user['status'] == 'blocked') {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "⛔ <b>Siz bloklangansiz!</b>\n\nAdministrator bilan bog'laning.",
                'parse_mode' => 'HTML'
            ]);
            exit;
        }
        
        if (!$user || $user['qabul'] == '❌') {
            $terms = getSetting($connect, 'terms_text');
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "👋 <b>Assalomu alaykum $first_name!</b>\n\n" . $terms . "\n\n✅ <b>Roziman</b> tugmasini bosing:",
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => "✅ Roziman", 'callback_data' => 'accept_terms']
                    ]]
                ])
            ]);
        } else {
            // Majburiy obunani tekshirish
            $channels = getMandatoryChannels($connect);
            $not_subscribed = [];
            
            foreach ($channels as $channel) {
                if ($channel['is_required'] && $channel['channel_type'] == 'public') {
                    $check = bot('getChatMember', [
                        'chat_id' => $channel['channel_id'],
                        'user_id' => $user_id
                    ]);
                    
                    if (!isset($check['result']) || !in_array($check['result']['status'], ['creator', 'administrator', 'member'])) {
                        $not_subscribed[] = $channel;
                    }
                }
            }
            
            if (!empty($not_subscribed)) {
                $keyboard = [];
                foreach ($not_subscribed as $channel) {
                    $keyboard[] = [[
                        'text' => "👉 " . $channel['channel_name'],
                        'url' => $channel['channel_link']
                    ]];
                }
                $keyboard[] = [[
                    'text' => "✅ Tasdiqlash",
                    'callback_data' => 'check_subscription'
                ]];
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "📢 <b>Quyidagi kanallarga obuna bo'ling:</b>\n\nObuna bo'lgach, ✅ <b>Tasdiqlash</b> tugmasini bosing.",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
                ]);
            } else {
                sendMainMenu($chat_id, $connect);
            }
        }
        exit;
    }

    // ==================== PANEL KOMANDASI (ADMIN) ====================
    if (isset($text) && $text == "/panel" && $is_admin) {
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "👨‍💼 <b>Admin paneliga xush kelibsiz!</b>\n\n<i>Quyidagi funksiyalardan foydalaning:</i>",
            'parse_mode' => 'HTML',
            'reply_markup' => $admin_main_panel
        ]);
        exit;
    }

    // ==================== CALLBACK QUERY BOSHQARUVI ====================
    if (isset($callback_data)) {
        // ADMIN PANELGA QAYTISH
        if ($callback_data == 'admin_panel') {
            bot('editMessageText', [
                'chat_id' => $chat_id,
                'message_id' => $message_id,
                'text' => "👨‍💼 <b>Admin paneli:</b>\n\n<i>Quyidagi funksiyalardan foydalaning:</i>",
                'parse_mode' => 'HTML',
                'reply_markup' => $admin_main_panel
            ]);
            exit;
        }
        
        // ==================== FOYDALANUVCHI FUNKSIYALARI ====================
        if ($callback_data == 'accept_terms') {
            safeQuery($connect, "UPDATE users SET qabul = '✅' WHERE user_id = ?", [$user_id]);
            
            bot('deleteMessage', [
                'chat_id' => $chat_id,
                'message_id' => $message_id
            ]);
            
            sendMainMenu($chat_id, $connect);
            exit;
        }
        
        if ($callback_data == 'check_subscription') {
            sendMainMenu($chat_id, $connect);
            exit;
        }
        
        if ($callback_data == 'back') {
            sendMainMenu($chat_id, $connect);
            exit;
        }
        
        if ($callback_data == 'subscribe') {
            $prices_text = "";
            $types = ['1oylik', '3oylik', '6oylik'];
            foreach ($types as $type) {
                $price = getSubscriptionPrice($connect, $type);
                $prices_text .= "• " . ucfirst($type) . " - " . formatPrice($price) . "\n";
            }
            
            bot('editMessageText', [
                'chat_id' => $chat_id,
                'message_id' => $message_id,
                'text' => "📋 <b>Obuna turini tanlang:</b>\n\n" . $prices_text,
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [
                        [['text' => "1 oylik", 'callback_data' => 'sub_1oy']],
                        [['text' => "3 oylik", 'callback_data' => 'sub_3oy']],
                        [['text' => "6 oylik", 'callback_data' => 'sub_6oy']],
                        [['text' => "🎟 Promokod kiritish", 'callback_data' => 'enter_promo']],
                        [['text' => "◀️ Orqaga", 'callback_data' => 'back']]
                    ]
                ])
            ]);
            exit;
        }
        
        if (in_array($callback_data, ['sub_1oy', 'sub_3oy', 'sub_6oy'])) {
            $type_map = [
                'sub_1oy' => '1oylik',
                'sub_3oy' => '3oylik',
                'sub_6oy' => '6oylik'
            ];
            
            $type = $type_map[$callback_data];
            $price = getSubscriptionPrice($connect, $type);
            
            $_SESSION['selected_subscription'] = $type;
            $_SESSION['subscription_price'] = $price;
            
            // Promokod tekshirish
            if (isset($_SESSION['selected_promo'])) {
                $promo = checkPromoCode($connect, $_SESSION['selected_promo'], $user_id);
                if ($promo && $promo['subscription_type'] == $type) {
                    $discount = $promo['discount_percent'];
                    $discounted_price = $price * (1 - $discount / 100);
                    $_SESSION['subscription_price'] = $discounted_price;
                    $price = $discounted_price;
                    
                    bot('answerCallbackQuery', [
                        'callback_query_id' => $callback_id,
                        'text' => "Promokod qo'llandi! $discount% chegirma",
                        'show_alert' => true
                    ]);
                }
            }
            
            // Karta tanlash
            $cards = getPaymentCards($connect);
            $keyboard = [];
            
            foreach ($cards as $card) {
                $last4 = substr($card['card_number'], -4);
                $keyboard[] = [[
                    'text' => "💳 {$card['card_type']} •••• {$last4}",
                    'callback_data' => "select_card_{$card['id']}"
                ]];
            }
            
            $keyboard[] = [[
                'text' => "🎟 Promokod kiritish",
                'callback_data' => 'enter_promo'
            ]];
            
            $keyboard[] = [[
                'text' => "◀️ Orqaga",
                'callback_data' => 'subscribe'
            ]];
            
            bot('editMessageText', [
                'chat_id' => $chat_id,
                'message_id' => $message_id,
                'text' => "💰 <b>" . ucfirst($type) . " obuna</b>\n\n" .
                        "💵 Narxi: " . formatPrice($price) . "\n\n" .
                        "💳 <b>To'lov kartasini tanlang:</b>",
                'parse_mode' => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
            ]);
            exit;
        }
        
if ($callback_data == 'enter_promo') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "🎟 <b>Promokod kiriting:</b>\n\n
Promokod kodini yuboring:",
'parse_mode' => 'HTML',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "◀️ Orqaga", 'callback_data' => 'subscribe']]
]
])
]);

safeQuery($connect, 
"UPDATE users SET step = 'enter_promo' 
WHERE user_id = ?", 
[$user_id]);
exit;
}

if (strpos($callback_data, 
'select_card_') === 0) {
$card_id = str_replace('select_card_', '', 
$callback_data);
$_SESSION['selected_card_id'] = $card_id;

$payment_info = getSetting($connect, 
'payment_info');
$cards = getPaymentCards($connect);
$selected_card = null;

foreach ($cards as $card) {
if ($card['id'] == $card_id) {
$selected_card = $card;
break;
}
}
            
if ($selected_card) {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "💳 <b>To'lov ma'lumotlari:</b>\n\n" .
"🏦 Bank: {$selected_card['bank_name']}\n" .
"💳 Karta: `{$selected_card['card_number']}`\n" .
"👤 Egasi: {$selected_card['card_owner']}\n" .
"📱 Telefon: {$selected_card['phone_number']}\n\n" .
"💰 Summa: " . formatPrice($_SESSION['subscription_price']) . 
"\n\n" .
$payment_info . "\n\n" .
"✅ To'lov qilib, chek skrinshotini yuboring.",
'parse_mode' => 'HTML',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "◀️ Karta tanlash", 'callback_data' => 'subscribe']],
[['text' => "❌ Bekor qilish", 'callback_data' => 'back']]
]
])
]);
                
safeQuery($connect, 
"UPDATE users SET step = 'waiting_screenshot' 
WHERE user_id = ?", 
[$user_id]);
}
exit;
}

if ($callback_data == 'profile') {
$subscription = getSubscription
($connect, 
$user_id);
$user = getUser
($connect, 
$user_id);

$text = "👤 *Sizning profilingiz*\n\n";
$text .= "🆔 ID: `$user_id`\n";
$text .= "👤 Ism: " 
. ($user['full_name'] ?? $first_name) 
. "\n";
$text .= "🔗 Username: @" 
. ($user['username'] ?? $username) . 
"\n";

if ($subscription && $subscription['status'] == 'active') {
$text .= "\n✅ *Faol obuna*\n";
$text .= "📅 Turi: " . ucfirst($subscription['type']) 
. "\n";
$text .= "⏰ Qolgan kunlar: 
{$subscription['days_left']}\n";
$text .= "🔑 Xavfsizlik kodi: 
`{$subscription['security_code']}`\n";
$text .= "💎 VIP: " 
. ($subscription['is_vip'] ? "✅" : "❌") 
. "\n";
} else {
$text .= "\n❌ *Obuna yo'q*\n";
$text .= "Obuna sotib olish uchun 
'🔔 Obuna bo'lish' tugmasini bosing.\n";
}

bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $text,
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "🔔 Obuna bo'lish", 'callback_data' => 'subscribe']],
[['text' => "◀️ Asosiy menyu", 'callback_data' => 'back']]
]
])
]);
exit;
}

if ($callback_data == 'terms') {
$terms = getSetting
($connect, 'terms_text');
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $terms,
'parse_mode' => 'HTML',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "◀️ Asosiy menyu", 'callback_data' => 'back']]
]
])
]);
exit;
}
        
if ($callback_data == 'manage') {
$subscription = getSubscription($connect, $user_id);

if (!$subscription || $subscription['status'] != 'active') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "❌ *Sizda faol obuna yo'q!\n\n
Obuna sotib olish uchun quyidagi tugmani bosing:*",
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "🔔 Obuna bo'lish", 'callback_data' => 'subscribe']],
[['text' => "◀️ Asosiy menyu", 'callback_data' => 'back']]
]
])
]);
exit;
}
            
$text = "⚙️ *Obunani boshqarish*\n\n";
$text .= "📅 Turi: " . ucfirst($subscription['type']) . "\n";
$text .= "⏰ Qolgan kunlar: 
{$subscription['days_left']}\n";
$text .= "🔑 Xavfsizlik kodi: `{$subscription['security_code']}`\n\n";
$text .= "💡 *Eslatma:* Xavfsizlik kodingizni hech kimga bermang!";

bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $text,
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "🔄 Yangilash", 'callback_data' => 'manage']],
[['text' => "◀️ Asosiy menyu", 'callback_data' => 'back']]
]
])
]);
exit;
}
        
// ==================== ADMIN FUNKSIYALARI ====================
if ($is_admin) {
// Admin statistika
if ($callback_data == 'admin_stats') {
// Umumiy statistika
$total_users = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) 
as count FROM users", []))['count'];
$active_subs = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) 
as count FROM subscriptions WHERE status='active'", []))['count'];
$today_users = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) 
as count FROM users WHERE DATE(created_at)=CURDATE()", []))['count'];
$today_payments = mysqli_fetch_assoc(safeQuery($connect, "SELECT SUM(amount) 
as total FROM payments WHERE DATE(created_at)=CURDATE() AND status='approved'", 
[]))['total'] ?? 0;
$total_payments = mysqli_fetch_assoc(safeQuery($connect, "SELECT SUM(amount) 
as total FROM payments WHERE status='approved'", []))['total'] ?? 0;

// VIP foydalanuvchilar
$vip_users = mysqli_fetch_assoc(safeQuery($connect, 
"SELECT COUNT(*) 
as count FROM subscriptions WHERE is_vip=1", []))['count'];

// Obuna turlari bo'yicha
$types = ['1oylik', '3oylik', '6oylik'];
$type_stats = "";
foreach ($types as $type) {
$count = mysqli_fetch_assoc(safeQuery($connect, 
"SELECT COUNT(*) 
as count FROM subscriptions WHERE type=? AND status='active'", 
[$type]))['count'];
$type_stats .= "• " . ucfirst($type) . ": $count ta\n";
}

bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "📊 *Bot statistikasi:*\n\n" .
"👥 *Jami foydalanuvchilar:* $total_users ta\n" .
"✅ *Faol obunachilar:* $active_subs ta\n" .
"💎 *VIP foydalanuvchilar:* $vip_users ta\n" .
"📈 *Bugun qo'shilgan:* $today_users ta\n\n" .
"💰 *Moliya statistikasi:*\n" .
"• Bugungi to'lovlar: " 
. formatPrice($today_payments) 
. "\n" .
"• Jami to'lovlar: " . formatPrice($total_payments) 
. "\n\n" .
"📋 *Obuna turlari:*\n$type_stats\n" .
"📅 *Sana:* " . date('d.m.Y H:i'),
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "🔄 Yangilash", 'callback_data' => 'admin_stats']],
[['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
]
])
]);
exit;
}
            
// FOYDALANUVCHILAR BOSHQARUVI
if ($callback_data == 'admin_users') {
bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => "👥 <b>Foydalanuvchilar boshqaruvi:</b>
\n\nKerakli bo'limni tanlang:",
'parse_mode' => 'HTML',
'reply_markup' => $users_management
]);
exit;
}

// BARCHA FOYDALANUVCHILAR
if ($callback_data == 'users_all') {
$result = safeQuery($connect, 
"SELECT u.*, s.status 
as sub_status, s.days_left, s.is_vip FROM users u 
LEFT JOIN subscriptions s ON u.user_id = s.user_id 
ORDER BY u.id DESC LIMIT 50", 
[]
);

$users_text = "👥 *Oxirgi 50 ta foydalanuvchi:*\n\n";
$count = 0;

while ($row = mysqli_fetch_assoc($result)) {
$count++;
$status_icon = $row['status'] == 'active' ? "✅" : "⛔";
$sub_icon = $row['sub_status'] == 'active' ? "✅" : "❌";
$vip_icon = $row['is_vip'] ? "💎" : "";

$users_text .= "$count. $status_icon ID: `{$row['user_id']}` 
$vip_icon\n";
$users_text .= "   👤 {$row['full_name']}\n";
$users_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . 
"\n";
$users_text .= "   🔔 Obuna: $sub_icon";

if ($row['sub_status'] == 'active') {
$users_text .= " ({$row['days_left']} kun)\n";
} else {
$users_text .= "\n";
}
                    
$users_text .= "   📅 " . date('d.m.Y', 
strtotime($row['created_at'])) . "\n\n";
}

bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $users_text,
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "📥 CSV yuklash", 'callback_data' => 'export_users_csv']],
[['text' => "🔍 Batafsil qidirish", 'callback_data' => 'admin_search']],
[['text' => "◀️ Orqaga", 'callback_data' => 'admin_users']]
]
])
]);
exit;
}

// FAOL OBUNACHILAR
if ($callback_data == 'users_active') {
$result = safeQuery($connect, 
"SELECT s.*, u.full_name, 
u.username FROM subscriptions s 
LEFT JOIN users u ON s.user_id = u.user_id 
WHERE s.status='active' 
ORDER BY s.days_left ASC LIMIT 30", 
[]
);

$active_text = "✅ *Faol obunachilar (30 ta):*
\n\n";
$count = 0;

while ($row = mysqli_fetch_assoc($result)) {
$count++;
$vip_icon = $row['is_vip'] ? "💎" : "";
$active_text .= "$count. 
$vip_icon ID: `{$row['user_id']}`\n";
$active_text .= "   👤 {$row['full_name']}
\n";
$active_text .= "   🔗 @" 
. ($row['username'] ?: "yo'q") . "\n";
$active_text .= "   📅 Qolgan kunlar: 
{$row['days_left']} kun\n";
$active_text .= "   
🏷 Turi: {$row['type']}\n";
$active_text .= "   
🔑 Kod: `{$row['security_code']}`
\n\n";
}

if ($count == 0) {
$active_text .= "Faol obunachilar yo'q.
\n";
}

bot('editMessageText', [
'chat_id' => $chat_id,
'message_id' => $message_id,
'text' => $active_text,
'parse_mode' => 'Markdown',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "📥 CSV yuklash", 'callback_data' => 'export_active_csv']],
[['text' => "◀️ Orqaga", 'callback_data' => 'admin_users']]
]
])
]);
exit;
}
            
            // MUDDATI TUGAYDIGANLAR
            if ($callback_data == 'users_expiring') {
                $result = safeQuery($connect, 
                    "SELECT s.*, u.full_name, u.username FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.status='active' AND s.days_left <= 7 ORDER BY s.days_left ASC LIMIT 30", 
                    []
                );
                
                $expiring_text = "⏰ *Muddati yaqinlashgan obunachilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $expiring_text .= "$count. ID: `{$row['user_id']}`\n";
                    $expiring_text .= "   👤 {$row['full_name']}\n";
                    $expiring_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $expiring_text .= "   ⚠️ Qolgan kunlar: {$row['days_left']} kun\n";
                    $expiring_text .= "   🏷 Turi: {$row['type']}\n\n";
                }
                
                if ($count == 0) {
                    $expiring_text .= "Muddati yaqinlashgan obunachilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $expiring_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "📲 Xabar yuborish", 'callback_data' => 'notify_expiring']],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_users']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // VIP FOYDALANUVCHILAR
            if ($callback_data == 'users_vip') {
                $result = safeQuery($connect, 
                    "SELECT s.*, u.full_name, u.username FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.is_vip=1 ORDER BY s.vip_since DESC LIMIT 30", 
                    []
                );
                
                $vip_text = "💎 *VIP foydalanuvchilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $vip_since = $row['vip_since'] ? date('d.m.Y', strtotime($row['vip_since'])) : "Noma'lum";
                    $vip_text .= "$count. ID: `{$row['user_id']}`\n";
                    $vip_text .= "   👤 {$row['full_name']}\n";
                    $vip_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $vip_text .= "   📅 VIP dan: $vip_since\n";
                    $vip_text .= "   🔔 Obuna: " . ($row['status'] == 'active' ? "✅" : "❌") . "\n\n";
                }
                
                if ($count == 0) {
                    $vip_text .= "VIP foydalanuvchilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $vip_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_users']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BLOKLANGANLAR
            if ($callback_data == 'users_blocked') {
                $result = safeQuery($connect, 
                    "SELECT * FROM users WHERE status='blocked' ORDER BY id DESC LIMIT 30", 
                    []
                );
                
                $blocked_text = "⛔ *Bloklangan foydalanuvchilar (30 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $blocked_text .= "$count. ID: `{$row['user_id']}`\n";
                    $blocked_text .= "   👤 {$row['full_name']}\n";
                    $blocked_text .= "   🔗 @" . ($row['username'] ?: "yo'q") . "\n";
                    $blocked_text .= "   📅 Bloklangan: " . date('d.m.Y', strtotime($row['updated_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $blocked_text .= "Bloklangan foydalanuvchilar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $blocked_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_users']]
                        ]
                    ])
                ]);
                exit;
            }
            

            
            // KUTILAYOTGAN TO'LOVLAR
            if ($callback_data == 'payments_pending') {
                $result = safeQuery($connect, 
                    "SELECT p.*, u.full_name, u.username FROM payments p 
                    LEFT JOIN users u ON p.user_id = u.user_id 
                    WHERE p.status='pending' ORDER BY p.id DESC LIMIT 20", 
                    []
                );
                
                $payments_text = "⏳ *Kutilayotgan to'lovlar (20 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $payments_text .= "$count. ID: `{$row['user_id']}`\n";
                    $payments_text .= "   👤 {$row['full_name']}\n";
                    $payments_text .= "   💰 " . formatPrice($row['amount']) . "\n";
                    $payments_text .= "   💳 " . ($row['card_type'] ?: "Noma'lum") . "\n";
                    $payments_text .= "   ⏰ " . date('H:i d.m.Y', strtotime($row['created_at'])) . "\n";
                    $payments_text .= "   [✅ Tasdiqlash](https://t.me/" . (explode('/', $_SERVER['PHP_SELF'])[0]) . "?start=approve_{$row['id']})\n\n";
                }
                
                if ($count == 0) {
                    $payments_text .= "Kutilayotgan to'lovlar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $payments_text,
                    'parse_mode' => 'Markdown',
                    'disable_web_page_preview' => true,
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                ['text' => "✅ Barchasini tasdiqlash", 'callback_data' => 'approve_all_pending'],
                                ['text' => "❌ Barchasini rad etish", 'callback_data' => 'reject_all_pending']
                            ],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_payments']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // TASDIQLANGAN TO'LOVLAR
            if ($callback_data == 'payments_approved') {
                $result = safeQuery($connect, 
                    "SELECT p.*, u.full_name, u.username FROM payments p 
                    LEFT JOIN users u ON p.user_id = u.user_id 
                    WHERE p.status='approved' ORDER BY p.id DESC LIMIT 20", 
                    []
                );
                
                $payments_text = "✅ *Tasdiqlangan to'lovlar (20 ta):*\n\n";
                $count = 0;
                $total = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $total += $row['amount'];
                    $payments_text .= "$count. ID: `{$row['user_id']}`\n";
                    $payments_text .= "   👤 {$row['full_name']}\n";
                    $payments_text .= "   💰 " . formatPrice($row['amount']) . "\n";
                    $payments_text .= "   ⏰ " . date('H:i d.m.Y', strtotime($row['approved_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $payments_text .= "Tasdiqlangan to'lovlar yo'q.\n";
                } else {
                    $payments_text .= "📊 *Jami:* " . formatPrice($total) . "\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $payments_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_payments']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // RAD ETILGAN TO'LOVLAR
            if ($callback_data == 'payments_rejected') {
                $result = safeQuery($connect, 
                    "SELECT p.*, u.full_name, u.username FROM payments p 
                    LEFT JOIN users u ON p.user_id = u.user_id 
                    WHERE p.status='rejected' ORDER BY p.id DESC LIMIT 20", 
                    []
                );
                
                $payments_text = "❌ *Rad etilgan to'lovlar (20 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $payments_text .= "$count. ID: `{$row['user_id']}`\n";
                    $payments_text .= "   👤 {$row['full_name']}\n";
                    $payments_text .= "   💰 " . formatPrice($row['amount']) . "\n";
                    $payments_text .= "   ⏰ " . date('H:i d.m.Y', strtotime($row['updated_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $payments_text .= "Rad etilgan to'lovlar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $payments_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_payments']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BUGUNGI TO'LOVLAR
            if ($callback_data == 'payments_today') {
                $result = safeQuery($connect, 
                    "SELECT p.*, u.full_name, u.username FROM payments p 
                    LEFT JOIN users u ON p.user_id = u.user_id 
                    WHERE DATE(p.created_at)=CURDATE() AND p.status='approved' ORDER BY p.id DESC", 
                    []
                );
                
                $payments_text = "📅 *Bugungi to'lovlar:*\n\n";
                $count = 0;
                $total = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $total += $row['amount'];
                    $payments_text .= "$count. ID: `{$row['user_id']}`\n";
                    $payments_text .= "   👤 {$row['full_name']}\n";
                    $payments_text .= "   💰 " . formatPrice($row['amount']) . "\n";
                    $payments_text .= "   ⏰ " . date('H:i', strtotime($row['approved_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $payments_text .= "Bugun to'lovlar yo'q.\n";
                } else {
                    $payments_text .= "📊 *Jami:* " . formatPrice($total) . " ($count ta)\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $payments_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_payments']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // JAMI MABLAG'
            if ($callback_data == 'payments_total') {
                $result = safeQuery($connect, 
                    "SELECT SUM(amount) as total, COUNT(*) as count FROM payments WHERE status='approved'", 
                    []
                );
                
                $row = mysqli_fetch_assoc($result);
                $total = $row['total'] ?? 0;
                $count = $row['count'] ?? 0;
                
                // Oylik statistikalar
                $monthly_stats = "";
                for ($i = 0; $i < 6; $i++) {
                    $month = date('Y-m', strtotime("-$i months"));
                    $month_result = safeQuery($connect, 
                        "SELECT SUM(amount) as total FROM payments 
                        WHERE status='approved' AND DATE_FORMAT(approved_at, '%Y-%m') = ?", 
                        [$month]
                    );
                    $month_row = mysqli_fetch_assoc($month_result);
                    $month_total = $month_row['total'] ?? 0;
                    
                    if ($month_total > 0) {
                        $month_name = date('F Y', strtotime($month . '-01'));
                        $monthly_stats .= "• $month_name: " . formatPrice($month_total) . "\n";
                    }
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "💰 *Jami mablag':*\n\n" .
                            "💵 Umumiy summa: " . formatPrice($total) . "\n" .
                            "📊 To'lovlar soni: $count ta\n\n" .
                            "📈 *Oylik statistikalar:*\n" . $monthly_stats,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_payments']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI TASDIQLASH
            if ($callback_data == 'approve_all_pending') {
                $result = safeQuery($connect, 
                    "SELECT * FROM payments WHERE status='pending'", 
                    []
                );
                
                $approved = 0;
                $failed = 0;
                
                while ($payment = mysqli_fetch_assoc($result)) {
                    $payment_id = $payment['id'];
                    $target_user_id = $payment['user_id'];
                    $type = $payment['type'] ?? '1oylik';
                    $days = $type == '1oylik' ? 30 : ($type == '3oylik' ? 90 : 180);
                    
                    // To'lovni tasdiqlash
                    safeQuery($connect, 
                        "UPDATE payments SET status='approved', admin_id=?, approved_at=NOW() WHERE id=?", 
                        [$user_id, $payment_id]
                    );
                    
                    // Obunani yaratish
                    try {
                        $security_code = createSubscription($connect, $target_user_id, $type, $days);
                        $approved++;
                        
                        // Foydalanuvchiga xabar
                        bot('sendMessage', [
                            'chat_id' => $target_user_id,
                            'text' => "🎉 *To'lovingiz tasdiqlandi!*\n\n" .
                                    "✅ *Obunangiz faollashtirildi!*\n" .
                                    "📅 *Muddati:* $days kun\n" .
                                    "🔑 *Xavfsizlik kodi:* `$security_code`\n\n" .
                                    "💡 *Eslatma:* Kodingizni hech kimga bermang!",
                            'parse_mode' => 'Markdown'
                        ]);
                    } catch (Exception $e) {
                        $failed++;
                    }
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ <b>To'lovlar tasdiqlandi!</b>\n\n" .
                            "✅ Tasdiqlandi: $approved ta\n" .
                            "❌ Xatolik: $failed ta",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'payments_pending']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI RAD ETISH
            if ($callback_data == 'reject_all_pending') {
                $result = safeQuery($connect, 
                    "SELECT * FROM payments WHERE status='pending'", 
                    []
                );
                
                $rejected = 0;
                
                while ($payment = mysqli_fetch_assoc($result)) {
                    $payment_id = $payment['id'];
                    $target_user_id = $payment['user_id'];
                    
                    // To'lovni rad etish
                    safeQuery($connect, 
                        "UPDATE payments SET status='rejected', admin_id=? WHERE id=?", 
                        [$user_id, $payment_id]
                    );
                    $rejected++;
                    
                    // Foydalanuvchiga xabar
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "❌ <b>To'lovingiz rad etildi!</b>\n\n" .
                                "Sabab: Noto'g'ri ma'lumotlar yoki skrinshot.\n" .
                                "Qayta urinib ko'ring yoki admin bilan bog'laning.",
                        'parse_mode' => 'HTML'
                    ]);
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "❌ <b>To'lovlar rad etildi!</b>\n\n" .
                            "Rad etildi: $rejected ta",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'payments_pending']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // TO'LOVNI TASDIQLASH (callback orqali)
            if (strpos($callback_data, 'approve_payment_') === 0) {
                $payment_id = str_replace('approve_payment_', '', $callback_data);
                $result = safeQuery($connect, "SELECT * FROM payments WHERE id = ?", [$payment_id]);
                $payment = mysqli_fetch_assoc($result);
                
                if ($payment) {
                    $target_user_id = $payment['user_id'];
                    $type = $payment['type'] ?? '1oylik';
                    $days = $type == '1oylik' ? 30 : ($type == '3oylik' ? 90 : 180);
                    
                    // To'lovni tasdiqlash
                    safeQuery($connect, 
                        "UPDATE payments SET status='approved', admin_id=?, approved_at=NOW() WHERE id=?", 
                        [$user_id, $payment_id]
                    );
                    
                    // Obunani yaratish
                    $security_code = createSubscription($connect, $target_user_id, $type, $days);
                    
                    // Foydalanuvchiga xabar
                    $target_user = getUser($connect, $target_user_id);
                    $user_name = $target_user['full_name'] ?? "Foydalanuvchi";
                    $user_username = $target_user['username'] ? "@" . $target_user['username'] : "Yo'q";
                    
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "🎉 *Tabriklaymiz $user_name!*\n\n" .
                                "✅ *To'lovingiz tasdiqlandi!*\n" .
                                "🔔 *Obunangiz faollashtirildi!*\n" .
                                "📅 *Muddati:* $days kun\n" .
                                "🔑 *Xavfsizlik kodi:* `$security_code`\n\n" .
                                "💡 *Eslatma:* Kodingizni hech kimga bermang!",
                        'parse_mode' => 'Markdown'
                    ]);
                    
                    bot('answerCallbackQuery', [
                        'callback_query_id' => $callback_id,
                        'text' => "To'lov tasdiqlandi!",
                        'show_alert' => true
                    ]);
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "✅ <b>To'lov tasdiqlandi!</b>\n\n" .
                                "👤 Foydalanuvchi: $user_name\n" .
                                "💠 Telegram: $user_username\n" .
                                "🆔 ID: `$target_user_id`\n" .
                                "💰 Summa: " . formatPrice($payment['amount']) . "\n" .
                                "📅 Obuna: $days kun\n\n" .
                                "📞 <b>Bog'lanish:</b> [Profil](tg://user?id=$target_user_id)",
                        'parse_mode' => 'HTML',
                        'reply_markup' => json_encode([
                            'inline_keyboard' => [
                                [['text' => "📞 Bog'lanish", 'url' => "tg://user?id=$target_user_id"]],
                                [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                            ]
                        ])
                    ]);
                }
                exit;
            }
            
            // TO'LOVNI RAD ETISH
            if (strpos($callback_data, 'reject_payment_') === 0) {
                $payment_id = str_replace('reject_payment_', '', $callback_data);
                $result = safeQuery($connect, "SELECT * FROM payments WHERE id = ?", [$payment_id]);
                $payment = mysqli_fetch_assoc($result);
                
                if ($payment) {
                    $target_user_id = $payment['user_id'];
                    
                    safeQuery($connect, 
                        "UPDATE payments SET status='rejected', admin_id=? WHERE id=?", 
                        [$user_id, $payment_id]
                    );
                    
                    // Foydalanuvchiga xabar
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "❌ <b>To'lovingiz rad etildi!</b>\n\n" .
                                "<i>Sabab: Noto'g'ri ma'lumotlar yoki skrinshot.</i>\n" .
                                "<i>Qayta urinib ko'ring yoki admin bilan bog'laning.</i>",
                        'parse_mode' => 'HTML'
                    ]);
                    
                    bot('answerCallbackQuery', [
                        'callback_query_id' => $callback_id,
                        'text' => "To'lov rad etildi!",
                        'show_alert' => true
                    ]);
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "❌ To'lov rad etildi!\n\nFoydalanuvchi: $target_user_id",
                    ]);
                }
                exit;
            }
                 
            // YANGI PROMOKOD QO'SHISH
            if ($callback_data == 'add_promo') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *Yangi promokod yaratish:*\n\n" .
                            "Promokod ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                            "`KOD|CHEGIRMA%|TURI|MAX_FOYDALANISH|AMAL QILISH MUDDATI`\n\n" .
                            "Masalan:\n" .
                            "`SUMMER50|50|1oylik|100|2024-12-31`\n\n" .
                            "Turlar: 1oylik, 3oylik, 6oylik\n" .
                            "Amal qilish muddati: 2024-12-31 (yyyy-mm-dd)\n" .
                            "Cheksiz muddat uchun: 0000-00-00",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_promos']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_promo' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // BARCHA PROMOKODLAR
            if ($callback_data == 'all_promos') {
                $result = safeQuery($connect, 
                    "SELECT * FROM promocodes ORDER BY created_at DESC LIMIT 50", 
                    []
                );
                
                $promos_text = "🎟 *Barcha promokodlar (50 ta):*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $status_icon = $row['is_active'] ? "✅" : "❌";
                    $valid_until = $row['valid_until'] == '0000-00-00' ? "Cheksiz" : date('d.m.Y', strtotime($row['valid_until']));
                    
                    $promos_text .= "$count. $status_icon *{$row['code']}*\n";
                    $promos_text .= "   📉 Chegirma: {$row['discount_percent']}%\n";
                    $promos_text .= "   🏷 Turi: {$row['subscription_type']}\n";
                    $promos_text .= "   🔢 Foydalanildi: {$row['used_count']}/{$row['max_uses']}\n";
                    $promos_text .= "   📅 Amal qilish: $valid_until\n\n";
                }
                
                if ($count == 0) {
                    $promos_text .= "Promokodlar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $promos_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_promos']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // FAOL PROMOKODLAR
            if ($callback_data == 'active_promos') {
                $result = safeQuery($connect, 
                    "SELECT * FROM promocodes WHERE is_active = 1 
                    AND (valid_until IS NULL OR valid_until >= CURDATE())
                    AND (max_uses = 0 OR used_count < max_uses)
                    ORDER BY created_at DESC", 
                    []
                );
                
                $promos_text = "✅ *Faol promokodlar:*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $valid_until = $row['valid_until'] == '0000-00-00' ? "Cheksiz" : date('d.m.Y', strtotime($row['valid_until']));
                    
                    $promos_text .= "$count. *{$row['code']}*\n";
                    $promos_text .= "   📉 Chegirma: {$row['discount_percent']}%\n";
                    $promos_text .= "   🏷 Turi: {$row['subscription_type']}\n";
                    $promos_text .= "   🔢 Qolgan: " . ($row['max_uses'] - $row['used_count']) . " ta\n";
                    $promos_text .= "   📅 Amal qilish: $valid_until\n\n";
                }
                
                if ($count == 0) {
                    $promos_text .= "Faol promokodlar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $promos_text,
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_promos']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // O'CHIRILGAN PROMOKODLAR
            if ($callback_data == 'inactive_promos') {
                $result = safeQuery($connect, 
                    "SELECT * FROM promocodes WHERE is_active = 0 ORDER BY created_at DESC", 
                    []
                );
                
                $promos_text = "❌ *O'chirilgan promokodlar:*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $promos_text .= "$count. *{$row['code']}*\n";
                    $promos_text .= "   📉 Chegirma: {$row['discount_percent']}%\n";
                    $promos_text .= "   🏷 Turi: {$row['subscription_type']}\n";
                    $promos_text .= "   📅 Yaratilgan: " . date('d.m.Y', strtotime($row['created_at'])) . "\n\n";
                }
                
                if ($count == 0) {
                    $promos_text .= "O'chirilgan promokodlar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $promos_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_promos']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // PROMOKOD STATISTIKASI
            if ($callback_data == 'promo_stats') {
                // Umumiy statistikalar
                $total_promos = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM promocodes", []))['count'];
                $active_promos = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM promocodes WHERE is_active = 1", []))['count'];
                $total_uses = mysqli_fetch_assoc(safeQuery($connect, "SELECT SUM(used_count) as total FROM promocodes", []))['total'] ?? 0;
                
                // Eng ko'p ishlatilgan promokodlar
                $result = safeQuery($connect, 
                    "SELECT code, used_count, discount_percent FROM promocodes 
                    ORDER BY used_count DESC LIMIT 5", 
                    []
                );
                
                $top_promos = "";
                $rank = 1;
                while ($row = mysqli_fetch_assoc($result)) {
                    $top_promos .= "$rank. *{$row['code']}* - {$row['used_count']} marta ({$row['discount_percent']}%)\n";
                    $rank++;
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "📊 *Promokod statistikasi:*\n\n" .
                            "🎟 Jami promokodlar: $total_promos ta\n" .
                            "✅ Faol promokodlar: $active_promos ta\n" .
                            "📈 Umumiy foydalanilgan: $total_uses marta\n\n" .
                            "🏆 *Eng ko'p ishlatilganlar:*\n$top_promos",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_promos']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // SOZLAMALAR BOSHQARUVI
            if ($callback_data == 'admin_settings') {
                $bot_name = getSetting($connect, 'bot_name', 'VIP Obuna Bot');
                $channel_link = getSetting($connect, 'channel_link', 'https://t.me/test_kanal');
                $channel_id = getSetting($connect, 'channel_id', '-1001234567890');
                $bot_status = getSetting($connect, 'bot_status', 'active');
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "⚙️ *Bot sozlamalari:*\n\n" .
                            "🤖 *Bot nomi:* $bot_name\n" .
                            "🔗 *Kanal havolasi:* $channel_link\n" .
                            "🆔 *Kanal ID:* $channel_id\n" .
                            "⚡ *Bot holati:* " . ($bot_status == 'active' ? "✅ Faol" : "⛔ Nofaol") . "\n\n" .
                            "Kerakli sozlamani tanlang:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $settings_management
                ]);
                exit;
            }
            
            // BOT NOMINI O'ZGARTIRISH
            if ($callback_data == 'set_botname') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "🤖 <b>Bot nomini o'zgartirish:</b>\n\n" .
                            "Joriy nom: " . getSetting($connect, 'bot_name', 'VIP Obuna Bot') . "\n\n" .
                            "Yangi nomni kiriting:",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_botname' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // XUSH KELISH MATNINI O'ZGARTIRISH
            if ($callback_data == 'set_welcome') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "👋 <b>Xush kelish matnini o'zgartirish:</b>*\n\n" .
                            "Joriy matn:\n" . getSetting($connect, 'welcome_text', '') . "\n\n" .
                            "Yangi matnni kiriting:",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_welcome' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // SHARTLAR MATNINI O'ZGARTIRISH
            if ($callback_data == 'set_terms') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "<b>📕 Shartlar matnini o'zgartirish:</b>\n\n" .
                            "Joriy matn:\n" . getSetting($connect, 'terms_text', '') . "\n\n" .
                            "Yangi matnni kiriting:",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_terms' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // REKLAMA MATNINI O'ZGARTIRISH
            if ($callback_data == 'set_ad') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "<b>📢 Reklama matnini o'zgartirish:</b>\n\n" .
                            "<i>Yangi reklama matnini kiriting:</i>",
                    'parse_mode' => 'HTML',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_ad' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // KANAL HAVOLASINI O'ZGARTIRISH
            if ($callback_data == 'set_channel_link') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "🔗 *Kanal havolasini o'zgartirish:*\n\n" .
                            "Joriy havola: " . getSetting($connect, 'channel_link', '') . "\n\n" .
                            "Yangi havolani kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_channel_link' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // KANAL ID O'ZGARTIRISH
            if ($callback_data == 'set_channel_id') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "🆔 *Kanal ID o'zgartirish:*\n\n" .
                            "Joriy ID: " . getSetting($connect, 'channel_id', '') . "\n\n" .
                            "Yangi ID ni kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_channel_id' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // TO'LOV KO'RSATMALARI
            if ($callback_data == 'set_payment_info') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "💬 *To'lov ko'rsatmalarini o'zgartirish:*\n\n" .
                            "Joriy ko'rsatma:\n" . getSetting($connect, 'payment_info', '') . "\n\n" .
                            "Yangi ko'rsatmani kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_payment_info' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // BOT HOLATI
            if ($callback_data == 'set_bot_status') {
                $current_status = getSetting($connect, 'bot_status', 'active');
                $new_status = $current_status == 'active' ? 'inactive' : 'active';
                $status_text = $new_status == 'active' ? "✅ Faol" : "⛔ Nofaol";
                
                updateSetting($connect, 'bot_status', $new_status);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "⚙️ *Bot holati o'zgartirildi!*\n\n" .
                            "Bot holati: $status_text",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BOG'LANISH MA'LUMOTI
            if ($callback_data == 'set_contact') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "📱 *Bog'lanish ma'lumotini o'zgartirish:*\n\n" .
                            "Joriy ma'lumot:\n" . getSetting($connect, 'contact_info', '') . "\n\n" .
                            "Yangi ma'lumotni kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_contact' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // QO'SHIMCHA MA'LUMOT
            if ($callback_data == 'set_extra') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "ℹ️ *Qo'shimcha ma'lumot o'zgartirish:*\n\n" .
                            "Qo'shimcha ma'lumotni kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_settings']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'set_extra' WHERE user_id = ?", [$user_id]);
                exit;
            }
                 
            // OMMAVIY KANAL QO'SHISH
            if ($callback_data == 'add_public_channel') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *Ommaviy kanal qo'shish:*\n\n" .
                            "Kanal ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                            "`KANAL NOMI|@USERNAME|HAVOLA|KANAL ID`\n\n" .
                            "Masalan:\n" .
                            "`Asosiy kanal|@test_kanal|https://t.me/test_kanal|-1001234567890`",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_public_channel' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // MAXFIY KANAL QO'SHISH
            if ($callback_data == 'add_private_channel') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *Maxfiy kanal qo'shish:*\n\n" .
                            "Kanal ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                            "`KANAL NOMI|KANAL ID`\n\n" .
                            "Masalan:\n" .
                            "`Maxfiy kanal|-1001234567890`\n\n" .
                            "Eslatma: Maxfiy kanallar uchun havola talab qilinmaydi.",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_private_channel' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // IJTIMOIY TARMOQ QO'SHISH
            if ($callback_data == 'add_social_channel') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *Ijtimoiy tarmoq qo'shish:*\n\n" .
                            "Ijtimoiy tarmoq ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                            "`NOMI|HAVOLA|ICON`\n\n" .
                            "Masalan:\n" .
                            "`Instagram|https://instagram.com/test|📸`\n\n" .
                            "Icon: 📸, 🎥, 🔗, 🌐 va h.k.",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_social_channel' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // KANALLAR RO'YXATI
            if ($callback_data == 'channels_list') {
                $channels = getMandatoryChannels($connect);
                $channels_text = "📋 *Majburiy obuna kanallari:*\n\n";
                
                if (empty($channels)) {
                    $channels_text .= "Hozircha kanal qo'shilmagan.\n";
                } else {
                    foreach ($channels as $index => $channel) {
                        $channels_text .= ($index + 1) . ". *{$channel['channel_name']}*\n";
                        $channels_text .= "   🔗 {$channel['channel_link']}\n";
                        $channels_text .= "   🆔 {$channel['channel_id']}\n";
                        $channels_text .= "   🏷 Turi: {$channel['channel_type']}\n";
                        $channels_text .= "   📊 Majburiy: " . ($channel['is_required'] ? "✅" : "❌") . "\n";
                        $channels_text .= "   ⚙️ Status: " . ($channel['status'] == 'active' ? "✅" : "❌") . "\n\n";
                    }
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $channels_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [
                                ['text' => "✏️ Tahrirlash", 'callback_data' => 'edit_channels'],
                                ['text' => "🗑 O'chirish", 'callback_data' => 'delete_channels']
                            ],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // KANAL SOZLAMALARI
            if ($callback_data == 'channels_settings') {
                $total_channels = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM mandatory_channels", []))['count'];
                $active_channels = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM mandatory_channels WHERE status='active'", []))['count'];
                $required_channels = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM mandatory_channels WHERE is_required=1", []))['count'];
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "⚙️ *Kanal sozlamalari:*\n\n" .
                            "📊 Jami kanallar: $total_channels ta\n" .
                            "✅ Faol kanallar: $active_channels ta\n" .
                            "📌 Majburiy kanallar: $required_channels ta\n\n" .
                            "Sozlamalarni tanlang:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "📌 Barchasini majburiy qilish", 'callback_data' => 'set_all_required']],
                            [['text' => "🔓 Barchasini ixtiyoriy qilish", 'callback_data' => 'set_all_optional']],
                            [['text' => "✅ Barchasini faollashtirish", 'callback_data' => 'activate_all_channels']],
                            [['text' => "❌ Barchasini o'chirish", 'callback_data' => 'deactivate_all_channels']],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // KANALLARNI TAHRIRLASH
            if ($callback_data == 'edit_channels') {
                $result = safeQuery($connect, 
                    "SELECT * FROM mandatory_channels ORDER BY sort_order", 
                    []
                );
                
                $channels_text = "✏️ *Kanallarni tahrirlash:*\n\n";
                $keyboard = [];
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $status_icon = $row['status'] == 'active' ? "✅" : "❌";
                    $required_icon = $row['is_required'] ? "📌" : "🔓";
                    
                    $channels_text .= "{$row['id']}. $status_icon $required_icon {$row['channel_name']}\n";
                    
                    $keyboard[] = [[
                        'text' => "{$row['id']}. {$row['channel_name']}",
                        'callback_data' => "edit_channel_{$row['id']}"
                    ]];
                }
                
                $keyboard[] = [['text' => "◀️ Orqaga", 'callback_data' => 'channels_list']];
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $channels_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
                ]);
                exit;
            }
            
            // KANALLARNI O'CHIRISH
            if ($callback_data == 'delete_channels') {
                $result = safeQuery($connect, 
                    "SELECT * FROM mandatory_channels ORDER BY sort_order", 
                    []
                );
                
                $channels_text = "🗑 *Kanallarni o'chirish:*\n\n";
                $keyboard = [];
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $channels_text .= "{$row['id']}. {$row['channel_name']} ({$row['channel_type']})\n";
                    
                    $keyboard[] = [[
                        'text' => "🗑 {$row['channel_name']}",
                        'callback_data' => "delete_channel_{$row['id']}"
                    ]];
                }
                
                $keyboard[] = [[
                    'text' => "🗑 Barchasini o'chirish",
                    'callback_data' => 'delete_all_channels'
                ]];
                $keyboard[] = [['text' => "◀️ Orqaga", 'callback_data' => 'channels_list']];
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $channels_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
                ]);
                exit;
            }
            
            // KANALNI O'CHIRISH
            if (strpos($callback_data, 'delete_channel_') === 0) {
                $channel_id = str_replace('delete_channel_', '', $callback_data);
                
                safeQuery($connect, "DELETE FROM mandatory_channels WHERE id = ?", [$channel_id]);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Kanal o'chirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Kanal o'chirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'delete_channels']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHA KANALLARNI O'CHIRISH
            if ($callback_data == 'delete_all_channels') {
                safeQuery($connect, "DELETE FROM mandatory_channels", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kanallar o'chirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kanallar o'chirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_channels']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI MAJBURIY QILISH
            if ($callback_data == 'set_all_required') {
              safeQuery($connect, 
            "UPDATE mandatory_channels SET is_required = 1", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kanallar majburiy qilindi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kanallar majburiy qilindi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'channels_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI IXTIYORIY QILISH
            if ($callback_data == 'set_all_optional') {
                safeQuery($connect, "UPDATE mandatory_channels SET is_required = 0", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kanallar ixtiyoriy qilindi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kanallar ixtiyoriy qilindi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'channels_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI FAQLLASHTIRISH
            if ($callback_data == 'activate_all_channels') {
                safeQuery($connect, "UPDATE mandatory_channels SET status = 'active'", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kanallar faollashtirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kanallar faollashtirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'channels_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHASINI O'CHIRISH
            if ($callback_data == 'deactivate_all_channels') {
                safeQuery($connect, "UPDATE mandatory_channels SET status = 'inactive'", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kanallar o'chirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kanallar o'chirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'channels_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BROADCAST XABAR YUBORISH
            if (strpos($callback_data, 'broadcast_') === 0) {
    $parts = explode('_', $callback_data);
    $target = $parts[1]; // active, inactive, vip, all
    
    // broadcast_id ni to'g'ri olish
    $broadcast_id = 'manual';
    if (isset($parts[2]) && $parts[2] != 'manual') {
        $broadcast_id = $parts[2];
    }
                $file_path = "broadcasts/$broadcast_id.txt";
                if (file_exists($file_path)) {
                    $message_text = file_get_contents($file_path);
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "✉️ *Xabar yuborish boshlandi...*\n\n" .
                                "🎯 *Auditoriya:* " . ucfirst($target) . "\n" .
                                "📝 *Xabar:* " . substr($message_text, 0, 100) . "...",
                        'parse_mode' => 'Markdown'
                    ]);
                    
                    // Auditoriyani aniqlash
                    $sql = "SELECT user_id FROM users WHERE status = 'active'";
                    $params = [];
                    
                    switch ($target) {
                        case 'active':
                            $sql .= " AND user_id IN (SELECT user_id FROM subscriptions WHERE status = 'active')";
                            break;
                        case 'inactive':
                            $sql .= " AND user_id NOT IN (SELECT user_id FROM subscriptions WHERE status = 'active')";
                            break;
                        case 'vip':
                            $sql .= " AND user_id IN (SELECT user_id FROM subscriptions WHERE is_vip = 1 AND status = 'active')";
                            break;
                        // 'all' holati uchun qo'shimcha shart yo'q
                    }
                    
                    $result = safeQuery($connect, $sql, $params);
                    $sent = 0;
                    $failed = 0;
                    $total = mysqli_num_rows($result);
                    
                    while ($row = mysqli_fetch_assoc($result)) {
                        try {
                            bot('sendMessage', [
                                'chat_id' => $row['user_id'],
                                'text' => $message_text,
                                'parse_mode' => 'Markdown'
                            ]);
                            $sent++;
                        } catch (Exception $e) {
                            $failed++;
                        }
                        
                        // Har 1000 ta xabardan so'ng progress ko'rsatish
                        if (($sent + $failed) % 1000 == 0) {
                            bot('editMessageText', [
                                'chat_id' => $chat_id,
                                'message_id' => $message_id,
                                'text' => "✉️ *Xabar yuborilmoqda...*\n\n" .
                                        "🎯 *Auditoriya:* " . ucfirst($target) . "\n" .
                                        "✅ *Yuborildi:* $sent\n" .
                                        "❌ *Yuborilmadi:* $failed\n" .
                                        "📊 *Jami:* $total",
                                'parse_mode' => 'Markdown'
                            ]);
                        }
                        
                        // 0.1 sekund kutish (limitlardan qochish uchun)
                        usleep(100000);
                    }
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "✅ *Xabar yuborish tugadi!*\n\n" .
                        "🎯 *Auditoriya:* " . ucfirst($target) . "\n" .
                       "✅ *Yuborildi:* $sent\n" .
                       "❌ *Yuborilmadi:* $failed\n" .
                       "📊 *Jami:* $total",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => $admin_back_panel
                    ]);
                    
                    if (file_exists($file_path)) {
                        unlink($file_path);
                    }
                }
                exit;
            }
            

            
            // FOYDALANUVCHI MA'LUMOTLARI
            if (strpos($callback_data, 'user_info_') === 0) {
                $target_user_id = str_replace('user_info_', '', $callback_data);
                $user_info = getUser($connect, $target_user_id);
                $subscription = getSubscription($connect, $target_user_id);
                
                if ($user_info) {
                    $status_icon = $user_info['status'] == 'active' ? "✅" : "⛔";
                    $sub_status = $subscription && $subscription['status'] == 'active' ? "✅" : "❌";
                    $sub_days = $subscription && $subscription['status'] == 'active' ? " ({$subscription['days_left']} kun)" : "";
                    $vip_status = $subscription && $subscription['is_vip'] ? "💎 VIP" : "🔘 Oddiy";
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "👤 *Foydalanuvchi ma'lumotlari:*\n\n" .
                                "$status_icon *Status:* " . ($user_info['status'] == 'active' ? "Faol" : "Bloklangan") . "\n" .
                                "🆔 *ID:* `$target_user_id`\n" .
                                "👤 *Ism:* {$user_info['full_name']}\n" .
                                "💠 *Telegram:* @" . ($user_info['username'] ?: "yo'q") . "\n" .
                                "🔔 *Obuna:* $sub_status$sub_days\n" .
                                "💎 *VIP statusi:* $vip_status\n" .
                                "📅 *Ro'yxatdan o'tgan:* " . date('d.m.Y H:i', strtotime($user_info['created_at'])) . "\n\n" .
                                "⬇️ *Boshqarish:*",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => json_encode([
                            'inline_keyboard' => [
                                [
                                    ['text' => $user_info['status'] == 'active' ? "⛔ Bloklash" : "✅ Blokdan ochish", 'callback_data' => "toggle_block_$target_user_id"],
                                    ['text' => $subscription && $subscription['is_vip'] ? "🔘 VIP olib tashlash" : "💎 VIP qilish", 'callback_data' => "toggle_vip_$target_user_id"]
                                ],
                                [
                                    ['text' => $subscription && $subscription['status'] == 'active' ? "❌ Obunani bekor qilish" : "✅ Obuna berish", 'callback_data' => "toggle_sub_$target_user_id"],
                                    ['text' => "📞 Bog'lanish", 'url' => "tg://user?id=$target_user_id"]
                                ],
                                [['text' => "◀️ Orqaga", 'callback_data' => 'admin_search']]
                            ]
                        ])
                    ]);
                }
                exit;
            }
            
            // FOYDALANUVCHI BLOKLASH/OCHISH
            if (strpos($callback_data, 'toggle_block_') === 0) {
                $target_user_id = str_replace('toggle_block_', '', $callback_data);
                $user_info = getUser($connect, $target_user_id);
                
                if ($user_info) {
                    $new_status = $user_info['status'] == 'active' ? 'blocked' : 'active';
                    $action_text = $new_status == 'blocked' ? "bloklandi" : "blokdan olindi";
                    
                    safeQuery($connect, 
                        "UPDATE users SET status = ? WHERE user_id = ?", 
                        [$new_status, $target_user_id]
                    );
                    
                    // Foydalanuvchiga xabar
                    if ($new_status == 'blocked') {
                        bot('sendMessage', [
                            'chat_id' => $target_user_id,
                            'text' => "⛔ *Siz bloklangansiz!*\n\n" .
                           "Sabab: Qoidabuzarlik yoki administrator qarori.\n" .
                          "Batafsil ma'lumot uchun admin bilan bog'laning.",
                            'parse_mode' => 'Markdown'
                        ]);
                    } else {
                        bot('sendMessage', [
                            'chat_id' => $target_user_id,
                            'text' => "✅ *Siz blokdan olindingiz!*\n\n" .
                             "Endi botdan foydalanishingiz mumkin.",
                            'parse_mode' => 'Markdown'
                        ]);
                    }
                    
                    bot('answerCallbackQuery', [
                        'callback_query_id' => $callback_id,
                        'text' => "Foydalanuvchi $action_text!",
                        'show_alert' => true
                    ]);
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "✅ *Foydalanuvchi $action_text!*\n\nID: `$target_user_id`",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => json_encode([
                          'inline_keyboard' => [
                          [['text' => "◀️ Orqaga", 'callback_data' => "user_info_$target_user_id"]]
                         ]
                        ])
                    ]);
                }
                exit;
            }
            
            // VIP QILISH/OLIB TASHLASH
            if (strpos($callback_data, 'toggle_vip_') === 0) {
                $target_user_id = str_replace('toggle_vip_', 
                '', $callback_data);
                $subscription = getSubscription
                ($connect, $target_user_id);
                
                if ($subscription) {
                    $new_vip_status = $subscription
                    ['is_vip'] ? 0 : 1;
                    $vip_since = $new_vip_status ? 
                    date('Y-m-d H:i:s') : null;
                    $action_text = $new_vip_status ? 
                    "VIP qilindi" : "VIP olib tashlandi";
                    
                    safeQuery($connect, 
                        "UPDATE subscriptions SET is_vip = ?, vip_since = ? WHERE user_id = ?", 
                        [$new_vip_status, $vip_since, $target_user_id]
                    );
                    
                    // Foydalanuvchiga xabar
                    if ($new_vip_status) {
                        bot('sendMessage', [
                            'chat_id' => $target_user_id,
                            'text' => "🎉 *Tabriklaymiz!*\n\n" .
                             "Siz VIP foydalanuvchi bo'ldingiz! 🎖\n" .
                             "Maxsus imtiyozlardan foydalanishingiz mumkin.",
                            'parse_mode' => 'Markdown'
                        ]);
                    }
                    
                    bot('answerCallbackQuery', [
                        'callback_query_id' => $callback_id,
                        'text' => "Foydalanuvchi $action_text!",
                        'show_alert' => true
                    ]);
                    
                    bot('editMessageText', [
                        'chat_id' => $chat_id,
                        'message_id' => $message_id,
                        'text' => "✅ *Foydalanuvchi $action_text!*\n\nID: `$target_user_id`",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => json_encode([
                            'inline_keyboard' => [
                                [['text' => "◀️ Orqaga", 'callback_data' => "user_info_$target_user_id"]]
                            ]
                        ])
                    ]);
                }
                exit;
            }
            
            // OBUNA BERISH/BEKOR QILISH
            if (strpos($callback_data, 'toggle_sub_') === 0) {
                $target_user_id = str_replace('toggle_sub_', '', $callback_data);
                $subscription = getSubscription($connect, $target_user_id);
                $user_info = getUser($connect, $target_user_id);
                
                if ($subscription && $subscription['status'] == 'active') {
                    // Obunani bekor qilish
                    safeQuery($connect, 
                        "UPDATE subscriptions SET status = 'expired', days_left = 0 WHERE user_id = ?", 
                        [$target_user_id]
                    );
                    
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "❌ *Obunangiz bekor qilindi!*\n\n" .
                       "Administrator tomonidan obunangiz bekor qilindi.\n" .
                       "Yangi obuna sotib olish uchun /start buyrug'ini yuboring.",
                        'parse_mode' => 'Markdown'
                    ]);
                    
                    $action_text = "obunasi bekor qilindi";
                } else {
                    // Obuna berish (1 oylik)
                    $security_code = createSubscription($connect, $target_user_id, '1oylik', 30);
                    
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "🎉 *Tabriklaymiz!*\n\n" .
                        "Administrator tomonidan sizga obuna berildi! ✅\n" .
                        "📅 *Muddati:* 30 kun\n" .
                        "🔑 *Xavfsizlik kodi:* `$security_code`\n\n" .
                        "💡 *Eslatma:* Kodingizni hech kimga bermang!",
                        'parse_mode' => 'Markdown'
                    ]);
                    
                    $action_text = "obuna berildi";
                }
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Foydalanuvchi $action_text!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Foydalanuvchi 
                    $action_text!*
                    \n\nID: `$target_user_id`",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                   'inline_keyboard' => [
                  [['text' => "◀️ Orqaga", 'callback_data' => "user_info_$target_user_id"]]
                        ]
                    ])
                ]);
                exit;
            }
                  
            // UZCARD QO'SHISH
            if ($callback_data == 'add_uzcard') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *UZCARD qo'shish:*\n\n" .
                   "Karta ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                   "`8600 1234 5678 9012|SHAMSHODBEK MAXAMMADJONOV|Kapital Bank|+998901234567`\n\n" .
                   "Masalan:\n" .
                    "`8600123456789012|SHAMSHODBEK MAXAMMADJONOV|Kapital Bank|+998901234567`",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_cards']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_uzcard' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // HUMO QO'SHISH
            if ($callback_data == 'add_humo') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *HUMO qo'shish:*\n\n" .
                  "Karta ma'lumotlarini quyidagi formatda kiriting:\n\n" .
                   "`9860 1234 5678 9012|SHAMSHODBEK MAXAMMADJONOV|Xalq Banki|+998901234567`\n\n" .
                  "Masalan:\n" .
                  "`9860246602163130|SHAMSHODBEK MAXAMMADJONOV|RAVNAQ BANK|+998901234567`",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_cards']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_humo' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // BARCHA KARTALAR
            if ($callback_data == 'all_cards') {
                $result = safeQuery($connect, 
                    "SELECT * FROM payment_cards ORDER BY card_type, sort_order", 
                    []
                );
                
                $cards_text = "💳 *Barcha to'lov kartalari:*\n\n";
                $count = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $count++;
                    $status_icon = $row['is_active'] ? "✅" : "❌";
                    $last4 = substr($row['card_number'], -4);
                    
                    $cards_text .= "$count. $status_icon *{$row['card_type']}* •••• $last4\n";
                    $cards_text .= "   👤 {$row['card_owner']}\n";
                    $cards_text .= "   🏦 {$row['bank_name']}\n";
                    $cards_text .= "   📱 {$row['phone_number']}\n\n";
                }
                
                if ($count == 0) {
                    $cards_text .= "Kartalar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $cards_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_cards']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // KARTA TAHRIRLASH
            if ($callback_data == 'edit_card') {
                $result = safeQuery($connect, 
                    "SELECT id, card_type, card_number FROM payment_cards ORDER BY id", 
                    []
                );
                
                $cards_text = "✏️ *Karta tahrirlash:*\n\n";
                $keyboard = [];
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $last4 = substr($row['card_number'], -4);
                    $cards_text .= "{$row['id']}. {$row['card_type']} •••• {$last4}\n";
                    
                    $keyboard[] = [[
                        'text' => "{$row['id']}. {$row['card_type']} •••• {$last4}",
                        'callback_data' => "edit_card_{$row['id']}"
                    ]];
                }
                
                $keyboard[] = [['text' => "◀️ Orqaga", 'callback_data' => 'admin_cards']];
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $cards_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode(['inline_keyboard' => $keyboard])
                ]);
                exit;
            }
            
            // Karta sozlamalari
            if ($callback_data == 'cards_settings') {
                $total_cards = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM payment_cards", []))['count'];
                $active_cards = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM payment_cards WHERE is_active=1", []))['count'];
                $uzcard_count = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM payment_cards WHERE card_type='UZCARD'", []))['count'];
                $humo_count = mysqli_fetch_assoc(safeQuery($connect, "SELECT COUNT(*) as count FROM payment_cards WHERE card_type='HUMO'", []))['count'];
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "⚙️ *Karta sozlamalari:*\n\n" .
                    "💳 Jami kartalar: $total_cards ta\n" .
                    "✅ Faol kartalar: $active_cards ta\n" .
                   "🔵 UZCARD: $uzcard_count ta\n" .
                    "🔴 HUMO: $humo_count ta\n\n" .
                    "Sozlamalarni tanlang:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "✅ Barchasini faollashtirish", 'callback_data' => 'activate_all_cards']],
                            [['text' => "❌ Barchasini o'chirish", 'callback_data' => 'deactivate_all_cards']],
                            [['text' => "🔁 Tartibni o'zgartirish", 'callback_data' => 'reorder_cards']],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_cards']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHA KARTALARNI FAQLLASHTIRISH
            if ($callback_data == 'activate_all_cards') {
                safeQuery($connect, "UPDATE payment_cards SET is_active = 1", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kartalar faollashtirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kartalar faollashtirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'cards_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // BARCHA KARTALARNI O'CHIRISH
            if ($callback_data == 'deactivate_all_cards') {
                safeQuery($connect, "UPDATE payment_cards SET is_active = 0", []);
                
                bot('answerCallbackQuery', [
                    'callback_query_id' => $callback_id,
                    'text' => "Barcha kartalar o'chirildi!",
                    'show_alert' => true
                ]);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Barcha kartalar o'chirildi!*",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'cards_settings']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // 1 OYLIK NARX O'ZGARTIRISH
            if ($callback_data == 'edit_price_1oylik') {
                $current_price = getSubscriptionPrice($connect, '1oylik');
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "💰 *1 oylik narxni o'zgartirish:*\n\n" .
                            "Joriy narx: " . formatPrice($current_price) . "\n\n" .
                            "Yangi narxni kiriting (faqat raqam):",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_prices']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'edit_price_1oylik' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // 3 OYLIK NARX O'ZGARTIRISH
            if ($callback_data == 'edit_price_3oylik') {
                $current_price = getSubscriptionPrice($connect, '3oylik');
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "💰 *3 oylik narxni o'zgartirish:*\n\n" .
                            "Joriy narx: " . formatPrice($current_price) . "\n\n" .
                            "Yangi narxni kiriting (faqat raqam):",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_prices']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'edit_price_3oylik' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // 6 OYLIK NARX O'ZGARTIRISH
            if ($callback_data == 'edit_price_6oylik') {
                $current_price = getSubscriptionPrice($connect, '6oylik');
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "💰 *6 oylik narxni o'zgartirish:*\n\n" .
                            "Joriy narx: " . formatPrice($current_price) . "\n\n" .
                            "Yangi narxni kiriting (faqat raqam):",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_prices']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'edit_price_6oylik' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // NARXLAR STATISTIKASI
            if ($callback_data == 'prices_stats') {
                $result = safeQuery($connect, 
                    "SELECT sp.subscription_type, sp.price, COUNT(s.id) as subscriber_count,
                    SUM(CASE WHEN s.status = 'active' THEN 1 ELSE 0 END) as active_count
                    FROM subscription_prices sp
                    LEFT JOIN subscriptions s ON sp.subscription_type = s.type
                    WHERE sp.is_active = 1
                    GROUP BY sp.subscription_type, sp.price
                    ORDER BY sp.duration_days", 
                    []
                );
                
                $stats_text = "📊 *Narxlar statistikasi:*\n\n";
                $total_revenue = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $revenue = $row['price'] * $row['subscriber_count'];
                    $total_revenue += $revenue;
                    
                    $stats_text .= "🔹 *" . ucfirst($row['subscription_type']) . "*\n";
                    $stats_text .= "   💰 Narxi: " . formatPrice($row['price']) . "\n";
                    $stats_text .= "   👥 Obunachilar: {$row['subscriber_count']} ta\n";
                    $stats_text .= "   ✅ Faollar: {$row['active_count']} ta\n";
                    $stats_text .= "   💵 Daromad: " . formatPrice($revenue) . "\n\n";
                }
                
                $stats_text .= "💰 *Jami daromad:* " . formatPrice($total_revenue);
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $stats_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                     'inline_keyboard' => [
                    [['text' => "◀️ Orqaga", 'callback_data' => 'admin_prices']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // CHEGIRMALAR
            if ($callback_data == 'discounts') {
                $result = safeQuery($connect, 
               "SELECT subscription_type, price, discount_price FROM subscription_prices 
               WHERE discount_price IS NOT NULL AND discount_price > 0 AND is_active = 1", 
                    []
                );
                
                $discounts_text = "💲 *Chegirmalar:*\n\n";
                
                if (mysqli_num_rows($result) > 0) {
                    while ($row = mysqli_fetch_assoc($result)) {
                        $discount = round((($row['price'] - $row['discount_price']) / $row['price']) * 100);
                        $discounts_text .= "🔹 *" . ucfirst($row['subscription_type']) . "*\n";
                        $discounts_text .= "   💰 Oddiy narx: " . formatPrice($row['price']) . "\n";
                        $discounts_text .= "   💲 Chegirmali: " . formatPrice($row['discount_price']) . "\n";
                        $discounts_text .= "   📉 Chegirma: $discount%\n";
                        $discounts_text .= "   💵 Jamg'arma: " . formatPrice($row['price'] - $row['discount_price']) . "\n\n";
                    }
                } else {
                    $discounts_text .= "Hozircha chegirmalar yo'q.\n";
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => $discounts_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                     'inline_keyboard' => [
                      [['text' => "➕ Chegirma qo'shish", 'callback_data' => 'add_discount']],
                      [['text' => "◀️ Orqaga", 'callback_data' => 'admin_prices']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // CHEGIRMA QO'SHISH
            if ($callback_data == 'add_discount') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *Chegirma qo'shish:*
                    \n\n" .
                   "Chegirma ma'lumotlarini quyidagi formatda kiriting:
                    \n\n" .
                   "`TURI|CHEGIRMA_NARXI`
                   \n\n" .
                   "Masalan:\n" .
                    "`1oylik|149000`
                    \n\n" .
                   "Turlar: 1oylik, 3oylik, 6oylik",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                     'inline_keyboard' => [
                     [['text' => "◀️ Orqaga", 'callback_data' => 'discounts']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, 
                "UPDATE users SET step = 'add_discount' WHERE user_id = ?", 
                [$user_id]);
                exit;
            }
                     
            // MUDDATI TUGAYDIGANLARGA XABAR YUBORISH
            if ($callback_data == 'notify_expiring') {
                $result = safeQuery($connect, 
                    "SELECT s.user_id, u.full_name, 
                    s.days_left FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.status='active' AND s.days_left <= 7", 
                    []
                );
                
                $notified = 0;
                $failed = 0;
                
                while ($row = mysqli_fetch_assoc($result)) {
                    try {
                        bot('sendMessage', [
                            'chat_id' => $row['user_id'],
                            'text' => "⚠️ *Eslatma!*\n\n" .
                            "Hurmatli {$row['full_name']},\n" .
                            "Sizning obunangizning muddati 
                            {$row['days_left']} kun qoldi.\n" .
                            "Obunangizni uzaytirish uchun /start buyrug'ini yuboring.\n\n" .
                            "💡 *Maslahat:* Muddati tugashidan oldin yangi obuna sotib oling!",
                            'parse_mode' => 'Markdown'
                        ]);
                        $notified++;
                    } catch (Exception $e) {
                        $failed++;
                    }
                    
                    usleep(50000); // 0.05 sekund kutish
                }
                
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "✅ *Xabar yuborish tugadi!*\n\n" .
                   "📨 Yuborildi: $notified ta\n" .
                    "❌ Yuborilmadi: $failed ta",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_expiring']]
                        ]
                    ])
                ]);
                exit;
            }
            
            // VIP QO'SHISH
            if ($callback_data == 'add_vip') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "➕ *VIP qo'shish:*\n\n" .
                            "VIP qilmoqchi bo'lgan foydalanuvchi ID sini kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_vip']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'add_vip' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // VIP OLIB TASHLASH
            if ($callback_data == 'remove_vip') {
                bot('editMessageText', [
                    'chat_id' => $chat_id,
                    'message_id' => $message_id,
                    'text' => "🗑 *VIP olib tashlash:*\n\n" .
                            "VIP dan olib tashlamoqchi bo'lgan foydalanuvchi ID sini kiriting:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "◀️ Orqaga", 'callback_data' => 'admin_vip']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'remove_vip' WHERE user_id = ?", [$user_id]);
                exit;
            }
            
            // FOYDALANUVCHILAR CSV EKSPORT
            if ($callback_data == 'export_users_csv') {
                $result = safeQuery($connect, 
                    "SELECT u.user_id, u.full_name, u.username, u.status, 
                    s.type, s.days_left, s.is_vip, u.created_at 
                    FROM users u 
                    LEFT JOIN subscriptions s ON u.user_id = s.user_id 
                    ORDER BY u.id DESC", 
                    []
                );
                
                $csv_content = "ID,Ism,Username,Status,Obuna turi,Qolgan kunlar,VIP,Ro'yxatdan o'tgan\n";
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $csv_content .= "{$row['user_id']},\"{$row['full_name']}\",@{$row['username']},{$row['status']},";
                    $csv_content .= "{$row['type']},{$row['days_left']},";
                    $csv_content .= ($row['is_vip'] ? "Ha" : "Yo'q") . ",";
                    $csv_content .= date('d.m.Y H:i', strtotime($row['created_at'])) . "\n";
                }
                
                $filename = "users_" . date('Y-m-d_H-i') . ".csv";
                file_put_contents("data/$filename", $csv_content);
                
                bot('sendDocument', [
                    'chat_id' => $chat_id,
                    'document' => new CURLFile(realpath("data/$filename")),
                    'caption' => "📥 *Foydalanuvchilar ro'yxati*\n\nFayl yuklandi: $filename",
                    'parse_mode' => 'Markdown'
                ]);
                
                exit;
            }
            
            // FAOL OBUNACHILAR CSV EKSPORT
            if ($callback_data == 'export_active_csv') {
                $result = safeQuery($connect, 
                    "SELECT s.user_id, u.full_name, u.username, s.type, 
                    s.days_left, s.security_code, s.is_vip, s.start_date, s.end_date 
                    FROM subscriptions s 
                    LEFT JOIN users u ON s.user_id = u.user_id 
                    WHERE s.status='active' 
                    ORDER BY s.days_left ASC", 
                    []
                );
                
                $csv_content = "ID,Ism,Username,Obuna turi,Qolgan kunlar,Xavfsizlik kodi,VIP,Boshlanish sanasi,Tugash sanasi\n";
                
                while ($row = mysqli_fetch_assoc($result)) {
                    $csv_content .= "{$row['user_id']},\"{$row['full_name']}\",@{$row['username']},{$row['type']},";
                    $csv_content .= "{$row['days_left']},{$row['security_code']},";
                    $csv_content .= ($row['is_vip'] ? "Ha" : "Yo'q") . ",";
                    $csv_content .= date('d.m.Y', strtotime($row['start_date'])) . ",";
                    $csv_content .= date('d.m.Y', strtotime($row['end_date'])) . "\n";
                }
                
                $filename = "active_subscribers_" . date('Y-m-d_H-i') . ".csv";
                file_put_contents("data/$filename", $csv_content);
                
                bot('sendDocument', [
                    'chat_id' => $chat_id,
                    'document' => new CURLFile(realpath("data/$filename")),
                    'caption' => "📥 *Faol obunachilar ro'yxati*\n\nFayl yuklandi: $filename",
                    'parse_mode' => 'Markdown'
                ]);
                
                exit;
            }
        }
    }

    // ==================== TEXT MESSAGE BOSHQARUVI (ADMIN) ====================
    if (isset($text) && $is_admin && isset($user_step)) {
        // BROADCAST XABAR YUBORISH
        if ($user_step == 'send_broadcast') {
            $broadcast_id = time() . '_' . $user_id;
            file_put_contents("broadcasts/$broadcast_id.txt", $text);
            
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "✅ *Xabar saqlandi!*\n\n" .
                        "Xabarni kimlarga yuborishni tanlang:",
                'parse_mode' => 'Markdown',
                'reply_markup' => $broadcast_options
            ]);
            
            safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
        
        // FOYDALANUVCHI QIDIRISH
        if ($user_step == 'search_user') {
            $search = mysqli_real_escape_string($connect, $text);
            
            // ID bo'yicha qidirish
            if (is_numeric($text)) {
                $user_info = getUser($connect, $text);
                if ($user_info) {
                    $subscription = getSubscription($connect, $text);
                    $status_icon = $user_info['status'] == 'active' ? "✅" : "⛔";
                    $sub_icon = $subscription && $subscription['status'] == 'active' ? "✅" : "❌";
                    
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => "🔍 *Qidiruv natijasi:*\n\n" .
                                "$status_icon *ID:* `{$user_info['user_id']}`\n" .
                                "👤 *Ism:* {$user_info['full_name']}\n" .
                                "💠 *Telegram:* @" . ($user_info['username'] ?: "yo'q") . "\n" .
                                "🔔 *Obuna:* $sub_icon\n" .
                                "📅 *Ro'yxatdan o'tgan:* " . date('d.m.Y', strtotime($user_info['created_at'])) . "\n\n" .
                                "⬇️ *Boshqarish:*",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => json_encode([
                            'inline_keyboard' => [
                        [['text' => "👤 Batafsil ma'lumot", 'callback_data' => 'user_info_' . $user_info['user_id']]],
                                [['text' => "📞 Bog'lanish", 'url' => "tg://user?id=" . $user_info['user_id']]],
                                [['text' => "◀️ Qayta qidirish", 'callback_data' => 'admin_search']]
                            ]
                        ])
                    ]);
                } else {
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => "❌ *Foydalanuvchi topilmadi!*\n\nID: `$text`",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => $admin_back_panel
                    ]);
                }
            } else {
                // Ism yoki username bo'yicha qidirish
                $result = safeQuery($connect, 
                    "SELECT * FROM users WHERE full_name LIKE ? OR username LIKE ? LIMIT 10", 
                    ["%$search%", "%$search%"]
                );
                
                if (mysqli_num_rows($result) > 0) {
                    $users_text = "🔍 *Qidiruv natijalari (10 ta):*
                    \n\n";
                    $count = 0;
                    
                    while ($row = mysqli_fetch_assoc($result)) {
                        $count++;
                        $subscription = getSubscription($connect, $row['user_id']);
                        $sub_icon = $subscription && $subscription
                        ['status'] == 'active' ? "✅" : "❌";
                        
                        $users_text .= "$count. ID: `{$row['user_id']}`\n";
                        $users_text .= "   👤 {$row['full_name']}\n";
                        $users_text .= "   💠 @" . ($row['username'] ?: "yo'q") . "\n";
                        $users_text .= "   🔔 Obuna: $sub_icon\n\n";
                    }
                    
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => $users_text,
                        'parse_mode' => 'Markdown',
                        'reply_markup' => json_encode([
                            'inline_keyboard' => [
                                [['text' => "🔍 ID bo'yicha qidirish", 'callback_data' => 'admin_search']],
                                [['text' => "◀️ Admin panel", 'callback_data' => 'admin_panel']]
                            ]
                        ])
                    ]);
                } else {
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => "❌ *Hech qanday foydalanuvchi topilmadi!*
                        \n\nQidiruv so'zi: `$text`",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => $admin_back_panel
                    ]);
                }
            }
            
            safeQuery(
            $connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // PROMOKOD QO'SHISH
        if ($user_step == 'add_promo') {
            $parts = explode('|', $text);
            if (count($parts) >= 4) {
                $code = trim($parts[0]);
                $discount = intval($parts[1]);
                $type = trim($parts[2]);
                $max_uses = intval($parts[3]);
                $valid_until = isset($parts[4]) 
                && $parts[4] != '0000-00-00' ? trim($parts[4]) : '0000-00-00';
                
                safeQuery($connect, 
                    "INSERT INTO promocodes 
                    (code, 
                    discount_percent, 
                    subscription_type, 
                    max_uses, 
                    valid_until) 
                    VALUES (?, ?, ?, ?, ?)", 
                    [$code, 
                    $discount, 
                    $type, 
                    $max_uses, 
                    $valid_until]
                );
                
                $valid_text = $valid_until == '0000-00-00' ? "Cheksiz" : $valid_until;
                
                bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "✅ *Promokod yaratildi!*\n\n" .
                 "🎟 *Kod:* `$code`\n" .
                "📉 *Chegirma:* $discount%\n" .
                "🏷 *Turi:* $type\n" .
               "🔢 *Maksimal:* $max_uses marta\n" .
               "📅 *Amal qilish muddati:* $valid_text",
                'parse_mode' => 'Markdown',
                'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*
                    \n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // OMMAVIY KANAL QO'SHISH
        if ($user_step == 'add_public_channel') {
            $parts = explode('|', $text);
            if (count($parts) >= 4) {
                $name = trim($parts[0]);
                $username = trim($parts[1]);
                $link = trim($parts[2]);
                $channel_id = trim($parts[3]);
                
                safeQuery($connect, 
                    "INSERT INTO mandatory_channels 
                    (channel_name, 
                    channel_username, 
                    channel_link, 
                    channel_id, 
                    channel_type) 
                    VALUES (?, ?, ?, ?, 'public')", 
                    [$name, $username, $link, $channel_id]
                );
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *Ommaviy kanal qo'shildi!*\n\n" .
                            "📢 *Nomi:* $name\n" .
                            "🔗 *Username:* $username\n" .
                            "🌐 *Havola:* $link\n" .
                            "🆔 *ID:* $channel_id\n" .
                            "🏷 *Turi:* Ommaviy",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*
                    \n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // MAXFIY KANAL QO'SHISH
        if ($user_step == 'add_private_channel') {
            $parts = explode('|', $text);
            if (count($parts) >= 2) {
                $name = trim($parts[0]);
                $channel_id = trim($parts[1]);
                
                safeQuery($connect, 
                    "INSERT INTO mandatory_channels 
                    (channel_name, 
                    channel_id, 
                    channel_type) 
                    VALUES (?, ?, 
                    'private')", 
                    [$name, $channel_id]
                );
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *Maxfiy kanal qo'shildi!*\n\n" .
                    "📢 *Nomi:* $name\n" .
                     "🆔 *ID:* $channel_id\n" .
                     "🏷 *Turi:* Maxfiy",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*
                    \n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // IJTIMOIY TARMOQ QO'SHISH
        if ($user_step == 'add_social_channel') {
            $parts = explode('|', $text);
            if (count($parts) >= 3) {
                $name = trim($parts[0]);
                $link = trim($parts[1]);
                $icon = trim($parts[2]);
                
                safeQuery($connect, 
                    "INSERT INTO mandatory_channels 
                    (channel_name, 
                    channel_link, 
                    channel_type, 
                    is_required) 
                    VALUES (?, ?, 'social', 0)", 
                    [$name, $link]
                );
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *Ijtimoiy tarmoq qo'shildi!*\n\n" .
                            "$icon *Nomi:* $name\n" .
                            "🔗 *Havola:* $link\n" .
                            "🏷 *Turi:* Ijtimoiy tarmoq",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*
                    \n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // UZCARD QO'SHISH
        if ($user_step == 'add_uzcard') {
            $parts = explode('|', $text);
            if (count($parts) >= 4) {
                $card_number = trim($parts[0]);
                $card_owner = trim($parts[1]);
                $bank_name = trim($parts[2]);
                $phone_number = trim($parts[3]);
                
                safeQuery($connect, 
                    "INSERT INTO payment_cards 
                    (card_type, 
                    card_number, 
                    card_owner, 
                    bank_name, 
                    phone_number) 
                    VALUES ('UZCARD', ?, ?, ?, ?)", 
                    [$card_number, $card_owner, $bank_name, $phone_number]
                );
                
                $last4 = substr($card_number, -4);
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *UZCARD qo'shildi!*\n\n" .
                            "🔵 *Karta:* `**** $last4`\n" .
                            "👤 *Egasi:* $card_owner\n" .
                            "🏦 *Bank:* $bank_name\n" .
                            "📱 *Telefon:* $phone_number",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*\n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
        
        // HUMO QO'SHISH
        if ($user_step == 'add_humo') {
            $parts = explode('|', $text);
            if (count($parts) >= 4) {
                $card_number = trim($parts[0]);
                $card_owner = trim($parts[1]);
                $bank_name = trim($parts[2]);
                $phone_number = trim($parts[3]);
                
                safeQuery($connect, 
                    "INSERT INTO payment_cards (card_type, card_number, card_owner, bank_name, phone_number) 
                    VALUES ('HUMO', ?, ?, ?, ?)", 
                    [$card_number, $card_owner, $bank_name, $phone_number]
                );
                
                $last4 = substr($card_number, -4);
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *HUMO qo'shildi!*\n\n" .
                            "🔴 *Karta:* `**** $last4`\n" .
                            "👤 *Egasi:* $card_owner\n" .
                            "🏦 *Bank:* $bank_name\n" .
                            "📱 *Telefon:* $phone_number",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*\n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
        
        // NARXNI O'ZGARTIRISH
        if (strpos($user_step, 'edit_price_') === 0) {
            $type = str_replace('edit_price_', '', $user_step);
            
            if (is_numeric($text)) {
                $new_price = floatval($text);
                safeQuery($connect, 
                    "UPDATE subscription_prices SET price = ? WHERE subscription_type = ?", 
                    [$new_price, $type]
                );
                
                bot('sendMessage', [
                  'chat_id' => $chat_id,
                  'text' => "✅ *Narx yangilandi!*\n\n" .
                         ucfirst($type) . " obuna narxi: " . formatPrice($new_price),
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Faqat raqam kiriting!*",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
        
        // CHEGIRMA QO'SHISH
        if ($user_step == 'add_discount') {
            $parts = explode('|', $text);
            if (count($parts) >= 2) {
                $type = trim($parts[0]);
                $discount_price = floatval($parts[1]);
                
                safeQuery($connect, 
                    "UPDATE subscription_prices SET discount_price = ? WHERE subscription_type = ?", 
                    [$discount_price, $type]
                );
                
                $current_price = getSubscriptionPrice($connect, $type);
                $discount = round((($current_price - $discount_price) / $current_price) * 100);
                
                bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "✅ *Chegirma qo'shildi!*\n\n" .
                 ucfirst($type) . " obuna:\n" .
               "💵 Oddiy narx: " . formatPrice($current_price) . "\n" .
                 "💲 Chegirmali: " . formatPrice($discount_price) . "\n" .
                "📉 Chegirma: $discount%",
                  'parse_mode' => 'Markdown',
                 'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri format!*\n\nTo'g'ri formatda kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
        
        // VIP QO'SHISH
        if ($user_step == 'add_vip') {
            if (is_numeric($text)) {
                $target_user_id = intval($text);
                $subscription = getSubscription($connect, $target_user_id);
                
                if ($subscription) {
                    safeQuery($connect, 
                        "UPDATE subscriptions SET is_vip = 1, vip_since = NOW() WHERE user_id = ?", 
                        [$target_user_id]
                    );
                    
                    $user_info = getUser($connect, $target_user_id);
                    $user_name = $user_info['full_name'] ?? "Foydalanuvchi";
                    
                    bot('sendMessage', [
                        'chat_id' => $target_user_id,
                        'text' => "🎉 *Tabriklaymiz $user_name!*\n\n" .
                                "Siz VIP foydalanuvchi bo'ldingiz! 🎖\n" .
                                "Maxsus imtiyozlardan foydalanishingiz mumkin.",
                        'parse_mode' => 'Markdown'
                    ]);
                    
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => "✅ *VIP qo'shildi!*\n\n" .
                       "Foydalanuvchi: $user_name\n" .
                         "ID: `$target_user_id`",
                        'parse_mode' => 'Markdown',
                        'reply_markup' => $admin_back_panel
                    ]);
                } else {
                    bot('sendMessage', [
                        'chat_id' => $chat_id,
                        'text' => "❌ *Foydalanuvchi topilmadi yoki obunasi yo'q!*",
                        'parse_mode' => 'Markdown'
                    ]);
                }
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Faqat raqam kiriting!*",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", [
            $user_id]);
            exit;
        }
        
        // VIP OLIB TASHLASH
        if ($user_step == 'remove_vip') {
            if (is_numeric($text)) {
                $target_user_id = intval($text);
                
                safeQuery($connect, 
                    "UPDATE subscriptions SET is_vip = 0, vip_since = NULL WHERE user_id = ?", 
                    [$target_user_id]
                );
                
                $user_info = getUser($connect, $target_user_id);
                $user_name = $user_info['full_name'] ?? "Foydalanuvchi";
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *VIP olib tashlandi!*\n\n" .
                            "Foydalanuvchi: $user_name\n" .
                            "ID: `$target_user_id`",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $admin_back_panel
                ]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Faqat raqam kiriting!*",
                    'parse_mode' => 'Markdown'
                ]);
            }
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", 
            [$user_id]);
            exit;
        }
        
        // SOZLAMALARNI O'ZGARTIRISH
        if (strpos($user_step, 'set_') === 0) {
            $setting_key = str_replace('set_', '', $user_step);
            
            updateSetting($connect, $setting_key, $text);
            
            $setting_names = [
                'botname' => "Bot nomi",
                'welcome' => "Xush kelish xabari", 
                'terms' => "Shartlar matni",
                'ad' => "Reklama matni",
                'channel_link' => "Kanal havolasi",
                'channel_id' => "Kanal ID",
                'payment_info' => "To'lov ko'rsatmasi",
                'contact' => "Bog'lanish ma'lumoti",
                'extra' => "Qo'shimcha ma'lumot"
            ];
            
            $name = $setting_names[$setting_key] ?? $setting_key;
            
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "✅ *$name yangilandi!*",
                'parse_mode' => 'Markdown',
                'reply_markup' => $admin_back_panel
            ]);
            
            safeQuery($connect, 
            "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            exit;
        }
    }
    
    // ADMIN QO'SHISH
if ($user_step == 'add_admin') {
    if (is_numeric($text)) {
        $target_user_id = intval($text);
        $target_user = getUser($connect, $target_user_id);
        
        if ($target_user) {
            // O'zini admin qilib qo'yishni oldini olish
            if ($target_user_id == $user_id) {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *O'zizni admin qilib qo'ya olmaysiz!*\n\n" .
                             "Boshqa foydalanuvchi ID sini kiriting.",
                    'parse_mode' => 'Markdown'
                ]);
            } else {
                // Admin rolini tanlash
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "👤 *Admin nomzod:* {$target_user['full_name']}\n" .
                             "🆔 *ID:* `$target_user_id`\n\n" .
                             "Admin rolini tanlang:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "👑 Bosh admin", 'callback_data' => "set_admin_role_super_$target_user_id"]],
                            [['text' => "👮 Moderator", 'callback_data' => "set_admin_role_mod_$target_user_id"]],
                            [['text' => "◀️ Bekor qilish", 'callback_data' => 'admins_plus']]
                        ]
                    ])
                ]);
            }
        } else {
            bot('sendMessage', [
                'chat_id' => $chat_id,
                'text' => "❌ *Foydalanuvchi topilmadi!*\n\n" .
                         "ID: `$text`\n" .
                         "Foydalanuvchi botda ro'yxatdan o'tmagan.",
                'parse_mode' => 'Markdown'
            ]);
        }
    } else {
        bot('sendMessage', [
            'chat_id' => $chat_id,
            'text' => "❌ *Faqat raqam kiriting!*\n\n" .
                     "Foydalanuvchi ID sini kiriting (faqat raqamlar).",
            'parse_mode' => 'Markdown'
        ]);
    }
    
    safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
    exit;
}
    // ==================== TEXT MESSAGE BOSHQARUVI (FOYDALANUVCHI) ====================
    if (isset($text) && isset($user_step)) {
        // PROMOKOD KIRITISH
        if ($user_step == 'enter_promo') {
            $promo = checkPromoCode($connect, $text, $user_id);
            
            if ($promo) {
                $_SESSION['selected_promo'] = $text;
                
                // Obuna turini tanlash sahifasiga qaytish
                $prices_text = "";
                $types = ['1oylik', '3oylik', '6oylik'];
                foreach ($types as $type) {
                    $price = getSubscriptionPrice($connect, $type);
                    
                    // Agar promokod shu tur uchun bo'lsa, chegirmalangan narxni ko'rsatish
                    if ($promo['subscription_type'] == $type || $promo['subscription_type'] == 'all') {
                        $discounted_price = $price * (1 - $promo['discount_percent'] / 100);
                        $prices_text .= "• " . ucfirst($type) . " - " . formatPrice($price) 
                        . " → " . formatPrice($discounted_price) . " ({$promo['discount_percent']}% chegirma)\n";
                    } else {
                        $prices_text .= "• " . ucfirst($type) . " - " . formatPrice($price) . "\n";
                    }
                }
                
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "✅ *Promokod qabul qilindi!*\n\n" .
                            "🎟 Promokod: `$text`\n" .
                            "📉 Chegirma: {$promo['discount_percent']}%\n\n" .
                            "📋 *Obuna turini tanlang:*\n\n" . $prices_text,
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "1 oylik", 'callback_data' => 'sub_1oy']],
                            [['text' => "3 oylik", 'callback_data' => 'sub_3oy']],
                            [['text' => "6 oylik", 'callback_data' => 'sub_6oy']],
                            [['text' => "◀️ Orqaga", 'callback_data' => 'subscribe']]
                        ]
                    ])
                ]);
                
                safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);
            } else {
                bot('sendMessage', [
                    'chat_id' => $chat_id,
                    'text' => "❌ *Noto'g'ri promokod!*\n\n" .
                            "Promokod noto'g'ri, 
                            muddati tugagan yoki siz allaqachon foydalangansiz.\n" .
                            "Qayta urinib ko'ring yoki obunani promokodsiz davom ettiring:",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => json_encode([
                        'inline_keyboard' => [
                            [['text' => "🔔 Obuna bo'lish (promokodsiz)", 'callback_data' => 'subscribe']],
                            [['text' => "🏠 Asosiy menyu", 'callback_data' => 'back']]
                        ]
                    ])
                ]);
            }
            exit;
        }
    }

    // ==================== TO'LOV SKRINSHOTI YUBORILGANDA ====================
if (isset($message['photo']) 
&& isset($user_step) 
&& $user_step == 'waiting_screenshot') {
$photo = end($message['photo']);
$file_id = $photo['file_id'];

// Faylni saqlash
$file_info = bot('getFile', 
['file_id' => $file_id]);
if (isset($file_info['result']['file_path'])) {
$file_url = "https://api.telegram.org/file/bot" . BOT_TOKEN . "/" . $file_info['result']['file_path'];
$file_name = "payments/" . time() . "_" . $user_id . ".jpg";
            
// Faylni yuklab olish
$ch = curl_init($file_url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
$file_content = curl_exec($ch);
curl_close($ch);

if ($file_content) {
file_put_contents($file_name, $file_content);
}
}

$type = $_SESSION['selected_subscription'] ?? '1oylik';
$price = $_SESSION['subscription_price'] ?? 
getSubscriptionPrice($connect, $type);
$selected_card_id = $_SESSION['selected_card_id'] ?? null;

// Karta ma'lumotlarini olish
$card_info = null;
if ($selected_card_id) {
$cards = getPaymentCards($connect);
foreach ($cards as $card) {
if ($card['id'] == $selected_card_id) {
$card_info = $card;
break;
}
}
}

// To'lovni bazaga yozish
safeQuery($connect, 
"INSERT INTO payments 
(user_id, amount, card_type, type, status, screenshot_url, created_at) 
VALUES (?, ?, ?, ?, 'pending', ?, NOW())", 
[$user_id, $price, $card_info ? 
$card_info['card_type'] : null, $type, $file_name]
);

$payment_id = mysqli_insert_id($connect);

// Promokodni ishlatish
if (isset($_SESSION['selected_promo'])) {
$promo = checkPromoCode($connect, 
$_SESSION['selected_promo'], $user_id);
if ($promo) {
usePromoCode($connect, $promo['id'], $user_id);
}
}

// Adminlarga yangi to'lov haqida xabar
foreach ($admin as $admin_id) {
bot('sendPhoto', [
'chat_id' => $admin_id,
'photo' => $file_id,
'caption' => "🔄 <b>Yangi to'lov so'rovi!</b>\n\n" .
"👤 <b>Foydalanuvchi:</b> [$first_name](tg://user?id=$user_id)\n" .
"💠 <b>Telegram:</b> @" . ($username ?: "yo'q") . "\n" .
"🆔 <b>ID:</b> `$user_id`\n" .
"💰 <b>Summa:</b> " . formatPrice($price) . "\n" .
"📅 <b>Obuna turi:</b> $type\n" .
"💳 <b>Karta:</b> " . ($card_info ? "{$card_info['card_type']} •••• " 
. substr($card_info['card_number'], -4) : "Noma'lum") . "\n" .
"🎟 <b>Promokod:</b> " . ($_SESSION['selected_promo'] ?? "Yo'q") . "\n" .
"⏰ <b>Vaqt:</b> " . date('H:i d.m.Y') . "\n\n" .
"📞 <b>Bog'lanish:</b> [Profil](tg://user?id=$user_id)",
'parse_mode' => 'HTML',
'reply_markup' => json_encode([
'inline_keyboard' => [
[
['text' => "✅ Tasdiqlash", 'callback_data' => "approve_payment_$payment_id"],
['text' => "❌ Rad etish", 'callback_data' => "reject_payment_$payment_id"]
],
[['text' => "📞 Bog'lanish", 'url' => "tg://user?id=$user_id"]]
]
])
]);
}

bot('sendMessage', [
'chat_id' => $chat_id,
'text' => "✅ <b>To'lov ma'lumotlari qabul qilindi!</b>\n\n" .
"Administrator tomonidan tekshirilmoqda. 
24 soat ichida javob beriladi.\n\n" .
"📋 <b>To'lov ma'lumotlari:</b>\n" .
"💵 Summa: " . formatPrice($price) . "\n" .
"📅 Obuna turi: " . ucfirst($type) . "\n" .
"🎟 Promokod: " . ($_SESSION['selected_promo'] ?? "Yo'q") . "\n" .
"⏰ To'lov vaqti: " . date('H:i d.m.Y'),
'parse_mode' => 'HTML',
'reply_markup' => json_encode([
'inline_keyboard' => [
[['text' => "◀️ Asosiy menyu", 'callback_data' => 'back']]
]
])
]);
        
safeQuery($connect, "UPDATE users SET step = 'none' WHERE user_id = ?", [$user_id]);

// Session o'zgaruvchilarini tozalash
unset(
$_SESSION['selected_subscription'], 
$_SESSION['subscription_price'],
$_SESSION['selected_card_id'],
$_SESSION['selected_promo']
);
exit;
}

// ==================== YORDAMCHI FUNKSIYALAR ====================
function sendMainMenu($chat_id, $connect) {
$user = getUser($connect, $chat_id);
$subscription = getSubscription($connect, $chat_id);

$welcome_text = getSetting($connect, 
'welcome_text', 'Assalomu alaykum! VIP obuna botiga xush kelibsiz.');
if ($subscription && $subscription['status'] == 'active') {
$menu = json_encode([
'inline_keyboard' => [
[['text' => "⚙️ Obunani boshqarish", 'callback_data' => 'manage']],
[['text' => "👤 Profil", 'callback_data' => 'profile'], 
['text' => "📕 Qoidalar", 'callback_data' => 'terms']],
[['text' => "💎 VIP KANAL", 'url' => 'https://t.me/+o3Cep1_webozMzli']]
]
]);

$text = "🏠 *Asosiy menyu*\n\n" . $welcome_text . "\n\n";
$text .= "✅ *Sizda faol obuna mavjud!*\n";
$text .= "📅 Qolgan kunlar: {$subscription['days_left']}\n";
$text .= "🔑 Xavfsizlik kodingiz: `{$subscription['security_code']}`";
} else {
$menu = json_encode([
'inline_keyboard' => [
[['text' => "🔔 Obuna bo'lish", 'callback_data' => 'subscribe']],
[['text' => "👤 Profil", 'callback_data' => 'profile'],
['text' => "📕 Qoidalar", 'callback_data' => 'terms']]
]
]);

$text = "🏠 *Asosiy menyu*\n\n" . $welcome_text . "\n\n";
$text .= "❌ *Sizda hali obuna yo'q*\n";
$text .= "Obuna sotib olish uchun '🔔 Obuna bo'lish' tugmasini bosing.";
}

bot('sendMessage', [
'chat_id' => $chat_id,
'text' => $text,
'parse_mode' => 'Markdown',
'reply_markup' => $menu
]);
}

// ==================== KUNLIK VAQTINCHALIK ISHLAR ====================
if (date('H:i') == '00:00') {
// Obuna kunlarini kamaytirish
safeQuery($connect, 
"UPDATE subscriptions SET days_left = days_left - 1 WHERE status = 'active' AND days_left > 0", 
[]
);

// Muddati tugagan obunalarni yopish
safeQuery($connect, 
"UPDATE subscriptions SET status = 'expired' WHERE status = 'active' AND days_left <= 0", 
[]
);

// Muddati tugagan obunachilarga xabar
$result = safeQuery($connect, 
"SELECT user_id FROM subscriptions WHERE status = 'expired' AND DATE(updated_at) = CURDATE()", 
[]
);

while ($row = mysqli_fetch_assoc($result)) {
bot('sendMessage', [
'chat_id' => $row['user_id'],
'text' => "🔔 <b>Obunangiz muddati tugadi!</b>\n\n
<i>Yangi obuna sotib olish uchun /start buyrug'ini yuboring.</i>",
'parse_mode' => 'HTML'
]);
}

// 3 kundan kam qolgan obunachilarga eslatma
$result = safeQuery($connect, 
"SELECT s.user_id, u.full_name, s.days_left FROM subscriptions s 
LEFT JOIN users u ON s.user_id = u.user_id 
WHERE s.status = 'active' AND s.days_left = 3", 
[]
);

while ($row = mysqli_fetch_assoc($result)) {
bot('sendMessage', [
'chat_id' => $row['user_id'],
'text' => "⚠️ <b>Eslatma!</b>
\n\n" .
"Hurmatli {$row['full_name']},
\n" .
"Sizning obunangizning muddati 3 kun qoldi.
\n" .
"Obunangizni uzaytirish uchun /start buyrug'ini yuboring.
\n\n" .
"💡 <b>Maslahat:</b> Muddati tugashidan oldin yangi obuna sotib oling!",
'parse_mode' => 'HTML'
]);
}
}

// Xatolarni aniqlash uchun xatoliklar logi
register_shutdown_function(function() {
$error = error_get_last();
if ($error) {
$log = date('Y-m-d H:i:s') . " - " . $error['message'] . " in " . $error['file'] . " on line " . $error['line'] . PHP_EOL;
file_put_contents("logs/errors.txt", $log, FILE_APPEND);
}

});

// Faqat bitta chiqish nuqtasi bo'lishi uchun
exit;
?>