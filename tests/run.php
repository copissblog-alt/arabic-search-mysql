<?php
declare(strict_types=1);
require __DIR__ . '/../src/ArabicSearch.php';
use Qeeid\ArabicSearch\ArabicSearch as S;

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

ok(S::norm('إدارة قواعد البيانات') === 'اداره قواعد البيانات', 'norm');
ok(S::norm('مُحَمَّد') === 'محمد' && S::norm('مـحـمـد') === 'محمد', 'harakat + tatweel');
ok(S::norm('مستشفى آمن') === 'مستشفي امن', 'alef maqsura + madda');
ok(S::like('50%_x') === '%50\%\_x%', 'like escapes');
ok(S::fulltext('إدارة البيانات') === '+(اداره الاداره) +(البيانات بيانات)', 'fulltext: ' . S::fulltext('إدارة البيانات'));
ok(S::fulltext('في -قاعدة +"x"') === '+(قاعده القاعده)', 'operators stripped, short words dropped: ' . S::fulltext('في -قاعدة +"x"'));
ok(S::fulltext('ال') === '', 'nothing usable');
try { S::migration('posts; DROP', 'title'); ok(false, 'identifier'); } catch (InvalidArgumentException) { ok(true, ''); }

// Integration (optional): ARABIC_SEARCH_DSN="mysql:host=localhost;dbname=test;charset=utf8mb4" php tests/run.php
$dsn = getenv('ARABIC_SEARCH_DSN');
if ($dsn) {
    $db = new PDO($dsn, getenv('DB_USER') ?: 'root', getenv('DB_PASS') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('DROP TABLE IF EXISTS arabic_search_test');
    $db->exec('CREATE TABLE arabic_search_test (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $words = ['إدارة', 'قواعد', 'البيانات', 'مدرسة', 'مستشفى', 'أحمد', 'إنشاء', 'آمن', 'مُحَمَّد', 'مـحـمـد', 'الخادم', 'برمجة', 'تعلّم', 'لغة', 'على', 'إلى'];
    // the same words as careless writers type them
    $variants = fn (string $w) => [$w, S::norm($w), strtr($w, ['أ' => 'ا', 'إ' => 'ا'])];
    mt_srand(5);
    $ins = $db->prepare('INSERT INTO arabic_search_test (title) VALUES (?)');
    $n = 3000;
    $db->beginTransaction();
    for ($i = 0; $i < $n; $i++) {
        $t = [];
        for ($k = 0; $k < 5; $k++) { $v = $variants($words[mt_rand(0, count($words) - 1)]); $t[] = $v[mt_rand(0, 2)]; }
        $ins->execute([implode(' ', $t)]);
    }
    $db->commit();
    $t0 = microtime(true);
    $db->exec(S::migration('arabic_search_test', 'title'));
    printf("migration on %d rows: %.2f s\n", $n, microtime(true) - $t0);

    $bad = 0;
    foreach ($db->query('SELECT title, title_norm FROM arabic_search_test') as $r) { if (S::norm($r['title']) !== $r['title_norm']) { $bad++; } }
    ok($bad === 0, "PHP norm == generated column on all rows (mismatches $bad)");
    $def = $db->query('SHOW CREATE TABLE arabic_search_test')->fetch(PDO::FETCH_NUM)[1];
    ok(! str_contains($def, 'xD8'), 'column definition kept CHAR(0x...)');

    $cnt = fn (string $sql, array $p) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return (int) $s->fetchColumn(); })();
    $q = 'اداره البيانات';
    $naive = $cnt('SELECT count(*) FROM arabic_search_test WHERE title LIKE ?', ['%اداره%']);
    $like  = $cnt('SELECT count(*) FROM arabic_search_test WHERE title_norm LIKE ?', [S::like('اداره')]);
    $ft    = $cnt('SELECT count(*) FROM arabic_search_test WHERE MATCH(title_norm) AGAINST (? IN BOOLEAN MODE)', [S::fulltext('اداره')]);
    printf("«اداره» as typed: naive LIKE %d, normalized LIKE %d, FULLTEXT %d\n", $naive, $like, $ft);
    ok($like > $naive && $ft === $like, 'normalized search finds every spelling');
    $hits = S::search($db, 'arabic_search_test', 'title', 'إدارة البيانات', ['id', 'title'], 5);
    ok(count($hits) === 5 && str_contains(S::norm($hits[0]['title']), 'اداره'), 'search() helper');
    $db->exec('DROP TABLE arabic_search_test');
    echo 'server: ', $db->query('SELECT version()')->fetchColumn(), "\n";
} else {
    echo "(set ARABIC_SEARCH_DSN to also run the MySQL/MariaDB integration test)\n";
}
echo "passed $pass, failed $fail\n";
exit($fail ? 1 : 0);
