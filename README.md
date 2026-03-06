<div align="center">

# 💎 VIP Subscription Bot — Telegram Membership CRM

**Telegram kanallar va guruhlar uchun avtomatlashtirilgan obuna va to'lovlarni boshqarish tizimi.**

[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-8.0%2B-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Telegram API](https://img.shields.io/badge/Telegram_Bot_API-v6.0%2B-2CA5E0?style=for-the-badge&logo=telegram&logoColor=white)](https://core.telegram.org/bots/api)

</div>

<br>

## 📋 Mundarija
- [Loyiha Haqida](#-loyiha-haqida)
- [Asosiy Imkoniyatlar](#-asosiy-imkoniyatlar)
- [Tizim Arxitekturasi va Xavfsizlik](#-tizim-arxitekturasi-va-xavfsizlik)
- [O'rnatish](#-ornatish)
- [Dasturchi](#-dasturchi)

---

## 💡 Loyiha Haqida
**VIP Subscription Bot** — bu Telegram auditoriyasini monetizatsiya qilish uchun mo'ljallangan kompleks CRM tizim. Foydalanuvchilar obuna sotib olishlari, to'lovlarni tasdiqlatishlari va maxsus VIP huquqlarga ega bo'lishlari mumkin. Tizim adminlar uchun keng qamrovli boshqaruv paneli, statistika va marketing vositalarini (promokodlar, chegirmalar) taqdim etadi.

---

## 🔥 Asosiy Imkoniyatlar

### 👤 Foydalanuvchi Moduli
- **Tier-based Subscriptions:** 1 oylik, 3 oylik va 6 oylik obuna tariflari.
- **Smart Promocodes:** Foizli chegirmalar, foydalanish limitlari va yaroqlilik muddatiga ega promokodlar tizimi.
- **Payment Verification:** P2P (Uzcard, Humo) to'lovlarni skrinshot orqali yuborish va admin tasdig'idan o'tkazish.
- **Mandatory Subscriptions:** Botdan foydalanishdan oldin ommaviy yoki maxfiy kanallarga a'zo bo'lishni talab qilish (Gating).
- **Auto-Notifications:** Obuna muddati tugashiga 3 kun va 7 kun qolganda avtomatik eslatmalar.

### 🛡 Admin Dashboard & RBAC (Role-Based Access Control)
- **Multi-level Admins:** `Super Admin` (to'liq huquq) va `Moderator` (faqat to'lovlarni tasdiqlash va ko'rish) rollari.
- **Real-Time Analytics:** Oylik daromad, faol obunachilar va VIP foydalanuvchilar statistikasi.
- **Data Export:** Foydalanuvchilar va admin harakatlari loglarini `.csv` formatida yuklab olish.
- **Advanced Broadcasting:** Xabarlarni qatlamlarga ajratib yuborish (Faqat faol obunachilarga, VIP'larga yoki barchaga).
- **Dynamic Configuration:** Bot menyusi orqali narxlarni, kartalarni va bot matnlarini kodni o'zgartirmasdan tahrirlash.

---

## 🏗 Tizim Arxitekturasi va Xavfsizlik
- **SQL Injection Protection:** Barcha ma'lumotlar bazasi so'rovlari maxsus `safeQuery()` (Prepared Statements) funksiyasi orqali himoyalangan.
- **State Management:** Foydalanuvchi harakatlari va qadamlari (steps) MySQL bazasida xavfsiz saqlanadi.
- **Error Handling:** Barcha tizim xatoliklari va cURL uzilishlari avtomatik ravishda `logs/errors.txt` fayliga yozib boriladi.

---

## 🚀 O'rnatish

### 1. Tizim Talablari
- Web Server (Apache/Nginx)
- PHP 8.0+ (cURL va MySQLi kengaytmalar bilan)
- MySQL/MariaDB xizmati
- SSL Sertifikat (Webhook uchun)

### 2. O'rnatish qadamlari

1. **Repozitoriyni klonlash:**
\`\`\`bash
git clone https://github.com/shamshodbekdev/vip-subscription-bot.git
cd vip-subscription-bot
\`\`\`

2. **Ma'lumotlar bazasini sozlash:**
Koddagi qattiq yozilgan (hardcoded) ma'lumotlar o'rniga o'z bazangizni ulang. Baza strukturasini avtomatik yaratish uchun brauzer orqali `sql.php` faylini bir marta ishga tushiring:
\`\`\`text
https://sizning-domeningiz.uz/vip-bot/sql.php
\`\`\`

3. **Konfiguratsiya:**
`bot.php` faylini ochib, quyidagi o'zgaruvchilarni o'zgartiring:
\`\`\`php
define("BOT_TOKEN", 'SIZNING_BOT_TOKENINGIZ');
$admin = ["123456789", "987654321"]; // Admin ID'lari
\`\`\`
*(Maslahat: Kelajakda ushbu qismlarni `.env` fayliga ko'chirish tavsiya etiladi).*

4. **Webhookni o'rnatish:**
Telegram API ga Webhookni ulang:
\`\`\`text
https://api.telegram.org/bot<SIZNING_TOKENINGIZ>/setWebhook?url=https://sizning-domeningiz.uz/vip-bot/bot.php
\`\`\`

---

## 📄 Litsenziya
Ushbu loyiha shaxsiy foydalanish va o'rganish maqsadida yozilgan.

---
<div align="center">
  <b>Barcha savollar va takliflar uchun: <a href="https://t.me/ShamshodbekDev">@ShamshodbekDev</a></b>
</div>