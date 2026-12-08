<?php

declare(strict_types=1);

// Generate a public preview with the existing reporting code and synthetic data.
$project = realpath($argv[1] ?? dirname(__DIR__));
if ($project === false || !is_file($project . '/vendor/autoload.php')) {
    throw new RuntimeException('Install Composer dependencies in the application checkout first.');
}

foreach ([
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'sqlite',
    'DB_DATABASE' => ':memory:',
    'DB_URL' => '',
    'CACHE_STORE' => 'array',
    'SESSION_DRIVER' => 'array',
    'MAIL_MAILER' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'PAO_DISABLE' => '1',
] as $name => $value) {
    putenv("$name=$value");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

require $project . '/vendor/autoload.php';
$app = require $project . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Preview export failed: ' . $error::class . "\n");
    exit(1);
});
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:'
    || config('database.connections.sqlite.url') || config('app.env') !== 'testing') {
    throw new RuntimeException('Preview generation requires an isolated SQLite in-memory database.');
}
if ($kernel->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Preview migrations failed.');
}


use App\Http\Controllers\Admin\FeeController;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\SmsDemoSeeder;

if ($kernel->call('db:seed', ['--class' => SmsDemoSeeder::class, '--force' => true]) !== 0) {
    throw new RuntimeException('Synthetic SMS seeding failed.');
}
$partial = Student::sole();
$secondUser = User::create([
    'name' => 'Demo learner 02', 'email' => 'preview-learner-02@example.test',
    'password' => bin2hex(random_bytes(24)), 'role' => 'student',
]);
$paid = $partial->replicate();
$paid->fill(['user_id' => $secondUser->id, 'admission_no' => 'DEMO-02', 'roll_no' => 'DEMO-02']);
$paid->save();
$receiver = User::where('role', 'admin')->sole();
$cases = [];
$money = static fn ($amount): string => '₹' . number_format((float) $amount, 2);

foreach ([
    ['Learner 01', $partial, ['tuition' => 40000, 'exam' => 5000]],
    ['Learner 02', $paid, ['tuition' => 70000, 'exam' => 5000]],
] as [$name, $student, $recordedPayments]) {
    foreach ($recordedPayments as $type => $amount) {
        $fee = FeeStructure::where('type', $type)->sole();
        FeePayment::create([
            'student_id' => $student->id, 'fee_structure_id' => $fee->id, 'amount' => $amount,
            'payment_date' => '2026-11-10', 'payment_method' => 'cash', 'received_by' => $receiver->id,
        ]);
    }

    $ledger = (new FeeController())->studentLedger($student)->getData();
    $rows = [];
    foreach ($ledger['structures']->sortBy('id') as $fee) {
        $paidForFee = $ledger['student']->feePayments->where('fee_structure_id', $fee->id)->sum('amount');
        $rows[] = [$fee->name, $money($fee->amount), $money($paidForFee), $money(max($fee->amount - $paidForFee, 0))];
    }
    $cases[] = [
        'name' => $name,
        'summary' => $student->course->name . ' · Academic session ' . $student->academicSession->name,
        'metrics' => [['Total due', $money($ledger['due'])], ['Recorded payments', $money($ledger['paid'])], ['Outstanding', $money($ledger['pending'])]],
        'columns' => ['Fee', 'Assessed', 'Paid', 'Remaining'],
        'rows' => $rows,
    ];
}

file_put_contents(
    dirname(__DIR__) . '/preview/report.json',
    json_encode(['cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL,
);
