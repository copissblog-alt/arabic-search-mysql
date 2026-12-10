# البحث العربي في MySQL وMariaDB: «احمد» تجد «أحمد» (PHP)

زائر يكتب «اداره قواعد البيانات» بلا همزة وبهاء في آخر الكلمة، كما يكتب أغلب الناس على الجوال. وعندك 780 مقالاً فيها العبارة، فيجد البحث 92 فقط، لأن الباقي مكتوب «إدارة» بالهمزة أو بالتاء المربوطة.

الحل: عمود مُطبَّع يحسبه MySQL/MariaDB وحده، وتطبيع كلمة البحث بالقواعد نفسها.

الشرح الكامل والتجارب على 200 ألف عنوان: https://qeeid.com/arabic-search-mysql-mariadb-hamza-normalization/

## لماذا لا يكفي الترميز (Collation)؟

جربنا الترميزات الشائعة على أزواج الكلمات التي يخلط بينها الكُتّاب. `utf8mb4_unicode_ci`، الأشهر في ووردبريس، يتجاهل التشكيل فقط. أما «أحمد/احمد» و«مدرسة/مدرسه» و«مستشفى/مستشفي» و«مـحـمـد/محمد» فمختلفة في كل الترميزات. ولا يوجد إعداد يحل هذا.

## الخطوة 1: العمود المطبّع

```bash
php -r 'require "src/ArabicSearch.php"; echo Qeeid\ArabicSearch\ArabicSearch::migration("posts", "title");'
```

يولّد هذا (وهو أيضاً في `sql/add-normalized-column.sql`):

```sql
ALTER TABLE `posts`
  ADD COLUMN `title_norm` VARCHAR(255) AS (
    REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(`title`,
      '[\\x{0622}\\x{0623}\\x{0625}\\x{0671}]', CHAR(0xD8A7 USING utf8mb4)),
      '\\x{0629}', CHAR(0xD987 USING utf8mb4)),
      '\\x{0649}', CHAR(0xD98A USING utf8mb4)),
      '[\\x{064B}-\\x{065F}\\x{0640}]', '')
  ) STORED,
  ADD FULLTEXT KEY `ft_title_norm` (`title_norm`);
```

العمود يتحدث وحده مع كل إدخال وتعديل، بلا تغيير في كود الحفظ. وأضافه MariaDB لـ 200 ألف صف في نحو 6 ثوانٍ.

**فخ واجهناه:** كتبنا الحرف البديل أولاً بالصيغة `_utf8mb4 X'D8A7'`، فنجح الاستعلام وحده، لكن MariaDB 10.11 حفظ التعريف نصاً حرفياً `'xD8xA7'`، فامتلأ العمود بكلمات مثل «الxD8xA7من». لهذا `CHAR(0xD8A7 USING utf8mb4)`. وبعد أي تعديل افحص `SHOW CREATE TABLE` وعينة من الصفوف.

## الخطوة 2: البحث

```php
require 'src/ArabicSearch.php';
use Qeeid\ArabicSearch\ArabicSearch;

// FULLTEXT (أسرع) وتقع إلى LIKE إن لم تبقَ كلمات من 3 حروف
$rows = ArabicSearch::search($pdo, 'posts', 'title', $_GET['q'], ['id', 'title'], 20);

// أو اكتب الاستعلام بنفسك
$st = $pdo->prepare('SELECT id, title FROM posts WHERE MATCH(title_norm) AGAINST (? IN BOOLEAN MODE) LIMIT 20');
$st->execute([ArabicSearch::fulltext($_GET['q'])]);
```

`fulltext()` تطبّع كل كلمة، وتحذف رموز BOOLEAN MODE (`+ - < > ( ) ~ * " @`) من كلام الزائر، وتجعل كل كلمة مطلوبة بـ «ال» أو بدونها: «البيانات» تجد «بيانات» والعكس.

## النتيجة (MariaDB 10.11، 200 ألف عنوان)

| البحث عن «اداره قواعد البيانات» | النتائج |
|---|---|
| LIKE على العنوان كما كتبه الزائر | 92 |
| LIKE بالإملاء الصحيح «إدارة» | 324 |
| على العمود المطبّع | 780 |

| السرعة (عدّ كل النتائج، وسيط 7 محاولات) | |
|---|---|
| LIKE على العمود المطبّع (قراءة الجدول كله) | 171 ms |
| FULLTEXT | 69 ms |

## انتبه

- أي اختلاف بين تطبيع PHP وتطبيع العمود يعني نتائج ناقصة لا ينبه إليها شيء. الاختبار يقارن الاثنين على كل الصفوف.
- جُرّب على MariaDB 10.11. والفكرة نفسها تصلح في MySQL 8، لكن جرّب التعريف على نسخة اختبار أولاً، فمحرك التعابير النمطية مختلف.
- `innodb_ft_min_token_size` الافتراضي 3: الكلمات الأقصر تُترك. لـ SQLite: [sqlite-fts5-arabic](https://github.com/copissblog-alt/sqlite-fts5-arabic).

## الاختبارات

```bash
php tests/run.php
# ومع قاعدة اختبار (تنشئ جدولاً مؤقتاً وتحذفه):
ARABIC_SEARCH_DSN="mysql:host=localhost;dbname=test;charset=utf8mb4" DB_USER=root DB_PASS= php tests/run.php
```

## الترخيص

MIT
