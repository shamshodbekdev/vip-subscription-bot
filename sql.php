<?php
$host = "localhost";
$username = "BAZA USERI";
$password = "Baza_Paroli_123";
$database = "BAZA NOMI";

$connect = mysqli_connect($host, $username, $password, $database);

if (!$connect) {
die("Database connection failed: " . mysqli_connect_error());
}

mysqli_set_charset($connect, "utf8mb4");

// Xavfsizlik funksiyasi
function safeQuery($connect, $sql, $params = []) {
    $stmt = mysqli_prepare($connect, $sql);
    if (!$stmt) {
        return false;
    }
    
    if (!empty($params)) {
        $types = '';
        foreach ($params as $param) {
            if (is_int($param)) {
                $types .= 'i';
            } elseif (is_float($param)) {
                $types .= 'd';
            } elseif (is_string($param)) {
                $types .= 's';
            } else {
                $types .= 'b';
            }
        }
        mysqli_stmt_bind_param($stmt, $types, ...$params);
    }
    
    if (!mysqli_stmt_execute($stmt)) {
        mysqli_stmt_close($stmt);
        return false;
    }
    
    $result = mysqli_stmt_get_result($stmt);
    mysqli_stmt_close($stmt);
    return $result;
}

// Asosiy jadvallarni yaratish
$tables = [
"users" => "
    CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNIQUE NOT NULL,
        full_name VARCHAR(255),
        username VARCHAR(255),
        qabul VARCHAR(10) DEFAULT '❌',
        status VARCHAR(20) DEFAULT 'active',
        is_admin TINYINT(1) DEFAULT 0,
        step VARCHAR(50) DEFAULT 'none',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
",
    
    "subscriptions" => "
        CREATE TABLE IF NOT EXISTS subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT UNIQUE NOT NULL,
            type VARCHAR(20) NOT NULL,
            start_date DATETIME,
            end_date DATETIME,
            days_left INT DEFAULT 0,
            security_code VARCHAR(10),
            status VARCHAR(20) DEFAULT 'pending',
            is_vip BOOLEAN DEFAULT FALSE,
            vip_since DATETIME,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_user_status (user_id, status),
            INDEX idx_status_enddate (status, end_date),
            FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "subscription_prices" => "
        CREATE TABLE IF NOT EXISTS subscription_prices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            subscription_type VARCHAR(20) UNIQUE NOT NULL,
            price DECIMAL(10,2) NOT NULL,
            discount_price DECIMAL(10,2),
            duration_days INT NOT NULL,
            is_active BOOLEAN DEFAULT TRUE,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "payment_cards" => "
        CREATE TABLE IF NOT EXISTS payment_cards (
            id INT AUTO_INCREMENT PRIMARY KEY,
            card_type VARCHAR(20) NOT NULL,
            card_number VARCHAR(50) NOT NULL,
            card_owner VARCHAR(255),
            bank_name VARCHAR(100),
            phone_number VARCHAR(20),
            is_active BOOLEAN DEFAULT TRUE,
            sort_order INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "mandatory_channels" => "
        CREATE TABLE IF NOT EXISTS mandatory_channels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            channel_name VARCHAR(255) NOT NULL,
            channel_username VARCHAR(255),
            channel_link VARCHAR(500) NOT NULL,
            channel_id VARCHAR(100) NOT NULL,
            channel_type VARCHAR(20) DEFAULT 'public',
            is_required BOOLEAN DEFAULT TRUE,
            status VARCHAR(20) DEFAULT 'active',
            sort_order INT DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "promocodes" => "
        CREATE TABLE IF NOT EXISTS promocodes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(50) UNIQUE NOT NULL,
            discount_percent INT NOT NULL,
            subscription_type VARCHAR(20),
            max_uses INT DEFAULT 1,
            used_count INT DEFAULT 0,
            valid_until DATE,
            is_active BOOLEAN DEFAULT TRUE,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "payments" => "
        CREATE TABLE IF NOT EXISTS payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            card_type VARCHAR(20),
            type VARCHAR(20),
            status VARCHAR(20) DEFAULT 'pending',
            screenshot_url TEXT,
            admin_id BIGINT,
            approved_at DATETIME,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_status (status),
            INDEX idx_user_created (user_id, created_at),
            FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "settings" => "
        CREATE TABLE IF NOT EXISTS settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            setting_key VARCHAR(100) UNIQUE NOT NULL,
            setting_value TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ",
    
    "user_promo_usage" => "
        CREATE TABLE IF NOT EXISTS user_promo_usage (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id BIGINT NOT NULL,
            promocode_id INT NOT NULL,
            used_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_promo (user_id, promocode_id),
            FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
            FOREIGN KEY (promocode_id) REFERENCES promocodes(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    "
];

// Jadvalarni yaratish
foreach ($tables as $table_name => $create_sql) {
    mysqli_query($connect, $create_sql);
}

// Boshlang'ich ma'lumotlarni qo'shish
$initial_prices = [
    ['1oylik', 199000, 30],
    ['3oylik', 499000, 90],
    ['6oylik', 899000, 180]
];

foreach ($initial_prices as $price) {
    $type = $price[0];
    $amount = $price[1];
    $days = $price[2];
    
    $check = mysqli_query($connect, "SELECT id FROM subscription_prices WHERE subscription_type='$type'");
    if (mysqli_num_rows($check) == 0) {
        mysqli_query($connect, "INSERT INTO subscription_prices (subscription_type, price, duration_days) 
                               VALUES ('$type', $amount, $days)");
    }
}

// Boshlang'ich sozlamalar
$default_settings = [
'bot_name' => 'VIP Obuna Bot',
'welcome_text' => 'Assalomu alaykum! VIP obuna botiga xush kelibsiz.',
'terms_text' => "📜 *Foydalanish shartlari:*\n\n1. Botdan faqat qonuniy maqsadlarda foydalaning\n2. Xavfsizlik kodini hech kimga bermang\n3. Har qanday noqonuniy harakatlar taqiqlanadi",
'payment_info' => "💳 *To'lov ko'rsatmasi:*\n1. Tanlagan kartaga to'lov qiling\n2. Chek skrinshotini yuboring\n3. 24 soat ichida obuna faollashtiriladi",
'channel_link' => 'https://t.me/test_kanal',
'channel_id' => '-1001234567890',
'contact_info' => "📞 Admin bilan bog'lanish: @admin_username",
'bot_status' => 'active'
];

foreach ($default_settings as $key => $value) {
$check = mysqli_query($connect, "SELECT id FROM settings WHERE setting_key='$key'");
if (mysqli_num_rows($check) == 0) {
mysqli_query($connect, "INSERT INTO settings (setting_key, setting_value) 
VALUES ('$key', '" . mysqli_real_escape_string($connect, $value) . "')");
}
}

// Boshlang'ich kartalar (agar mavjud bo'lmasa)
$initial_cards = [
['UZCARD', '8600 12** **** 1234', 'Maxammadjonov Shamshodbek', 'Kapital Bank', '+998901234567'],
['HUMO', '9860 12** **** 5678', 'Shamshodbek Maxammadjonov', 'Xalq Banki', '+998901234568']
];

foreach ($initial_cards as $card) {
$check = mysqli_query($connect, "SELECT id FROM payment_cards WHERE card_number LIKE '" . substr($card[1], 0, 4) . "%'");
if (mysqli_num_rows($check) == 0) {
mysqli_query($connect, "INSERT INTO payment_cards (card_type, card_number, card_owner, bank_name, phone_number) 
VALUES ('{$card[0]}', '{$card[1]}', '{$card[2]}', '{$card[3]}', '{$card[4]}')");
}
}

// Boshlang'ich kanal (agar mavjud bo'lmasa)
$check = mysqli_query($connect, "SELECT id FROM mandatory_channels LIMIT 1");
if (mysqli_num_rows($check) == 0) {
mysqli_query($connect, "INSERT INTO mandatory_channels (channel_name, channel_username, channel_link, channel_id) 
VALUES ('Test Kanal', '@test_kanal', 'https://t.me/test_kanal', '-1001234567890')");
}

// Admins jadvali (bot.php uchun kerak)
$tables["admins"] = "
    CREATE TABLE IF NOT EXISTS admins (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNIQUE NOT NULL,
        added_by BIGINT,
        role VARCHAR(50) DEFAULT 'moderator',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
";

echo "Database setup completed successfully!";
?>