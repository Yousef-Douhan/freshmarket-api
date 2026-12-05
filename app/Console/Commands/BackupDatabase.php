<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * نسخة احتياطية يومية لقاعدة البيانات (MySQL/MariaDB) بـ mysqldump، مضغوطة gzip،
 * في storage/app/backups، ويُحتفظ بآخر --keep نسخة فقط.
 *
 *   php artisan freshmarket:backup
 *   php artisan freshmarket:backup --keep=30
 *
 * يعمل تلقائياً كل ليلة عبر الجدولة (routes/console.php) إذا أُضيف cron الخاص بـ schedule:run على الخادم.
 * انسخ مجلد backups لمكان خارج الخادم (Google Drive مثلاً) من وقت لآخر.
 */
class BackupDatabase extends Command
{
    protected $signature = 'freshmarket:backup {--keep=14 : عدد النسخ التي تبقى}';

    protected $description = 'نسخة احتياطية مضغوطة لقاعدة البيانات (على خادم Linux)';

    public function handle(): int
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        if (! in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->error('النسخ الاحتياطي يدعم MySQL و MariaDB فقط.');

            return self::FAILURE;
        }

        $dir = storage_path('app/backups');
        File::ensureDirectoryExists($dir);
        $file = $dir.'/freshmarket-'.now()->format('Y-m-d_His').'.sql.gz';

        // كلمة المرور عبر متغير بيئة MYSQL_PWD حتى لا تظهر في قائمة العمليات على الخادم
        $command = sprintf(
            'mysqldump --single-transaction --quick --routines --default-character-set=utf8mb4 -h %s -P %s -u %s %s | gzip > %s',
            escapeshellarg((string) $config['host']),
            escapeshellarg((string) $config['port']),
            escapeshellarg((string) $config['username']),
            escapeshellarg((string) $config['database']),
            escapeshellarg($file),
        );

        $result = Process::timeout(600)
            ->env(['MYSQL_PWD' => (string) ($config['password'] ?? '')])
            ->run(['bash', '-o', 'pipefail', '-c', $command]);

        if (! $result->successful() || ! File::exists($file) || File::size($file) < 100) {
            File::delete($file);
            $this->error('فشل النسخ الاحتياطي: '.trim($result->errorOutput()));

            return self::FAILURE;
        }

        $this->info('تم: '.basename($file).' ('.number_format(File::size($file) / 1024, 1).' KB)');

        $keep = max(1, (int) $this->option('keep'));
        $old = collect(File::glob($dir.'/freshmarket-*.sql.gz'))->sortDesc()->slice($keep);
        $old->each(fn (string $path) => File::delete($path));
        if ($old->isNotEmpty()) {
            $this->line('حُذفت '.$old->count().' نسخة قديمة.');
        }

        return self::SUCCESS;
    }
}
