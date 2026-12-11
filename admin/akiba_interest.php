<?php

require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/AkibaInterestService.php';
require_once __DIR__ . '/../classes/EodRunLogger.php';
require_once __DIR__ . '/admin_layout.php';

Auth::requireAdmin();
Auth::startSession();
$pdo = Database::connection();
$isAdmin = Auth::adminRole() === 'admin';
$message = (string)($_SESSION['flash_message'] ?? '');
$messageType = (string)($_SESSION['flash_message_type'] ?? 'info');
unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);

if (empty($_SESSION['akiba_eod_csrf'])) {
    $_SESSION['akiba_eod_csrf'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_akiba_eod') {
    $manualRunId = bin2hex(random_bytes(6));
    try {
        if (!$isAdmin) {
            throw new RuntimeException('Only an administrator can run Akiba EOD manually.');
        }
        if (!hash_equals((string)$_SESSION['akiba_eod_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Your session expired. Refresh the page and try again.');
        }

        EodRunLogger::write('akiba-interest-eod-manual', 'START', "Admin-triggered run {$manualRunId} started.");
        $result = AkibaInterestService::runEndOfDay($pdo);
        $_SESSION['flash_message'] = sprintf(
            'Akiba EOD completed for %s. Entries posted: %d. Interest posted: KES %s.',
            $result['batch_date'],
            $result['processed'],
            number_format((float)$result['interest'], 2)
        );
        $_SESSION['flash_message_type'] = 'success';
        EodRunLogger::write('akiba-interest-eod-manual', 'SUCCESS', sprintf(
            'Admin-triggered run %s completed; batch date=%s; entries posted=%d; interest posted=KES %s; annual rate=%s%%.',
            $manualRunId,
            $result['batch_date'], $result['processed'], number_format((float)$result['interest'], 2), number_format((float)$result['rate'], 4)
        ));
    } catch (Throwable $error) {
        $_SESSION['flash_message'] = $error->getMessage();
        $_SESSION['flash_message_type'] = 'danger';
        try {
            EodRunLogger::write('akiba-interest-eod-manual', 'ERROR', "Admin-triggered run {$manualRunId} failed: " . $error->getMessage());
        } catch (Throwable $logError) {
            error_log('Unable to write Akiba manual EOD log: ' . $logError->getMessage());
        }
    }

    header('Location: akiba_interest');
    exit;
}

$pageError = '';
$totals = ['interest_total' => 0, 'contribution_total' => 0, 'balance_total' => 0];
$monthly = [];
$members = [];
$interestRate = 0.0;
$lastCalculated = null;
try {
    AkibaInterestService::ensureTables($pdo);
    $interestRate = AkibaInterestService::currentRate($pdo);

    $totals = $pdo->query("SELECT
        COALESCE(SUM(COALESCE(a.InterestBalance, 0)), 0) AS interest_total,
        COALESCE(SUM(b.contribution), 0) AS contribution_total,
        COALESCE(SUM(b.contribution + COALESCE(a.InterestBalance, 0)), 0) AS balance_total
      FROM (
        SELECT m.MemberID, GREATEST(0, COALESCE(w.akiba, 0) - COALESCE(x.withdrawals, 0)) AS contribution
        FROM members m
        LEFT JOIN (SELECT MemberID, SUM(AkibaAmount) AS akiba FROM SaccoWallets GROUP BY MemberID) w ON w.MemberID = m.MemberID
        LEFT JOIN (SELECT MemberID, SUM(Amount) AS withdrawals FROM withdrawals GROUP BY MemberID) x ON x.MemberID = m.MemberID
        WHERE m.Status <> 'Deleted'
      ) b
      LEFT JOIN akiba_interest_accounts a ON a.MemberID = b.MemberID")->fetch() ?: $totals;

    $monthly = $pdo->query("SELECT DATE_FORMAT(CalculationDate, '%Y-%m') AS calculation_month, SUM(InterestAmount) AS interest, COUNT(*) AS entries
      FROM akiba_interest_transactions
      WHERE CalculationDate >= DATE_SUB(CURDATE(), INTERVAL 11 MONTH)
      GROUP BY DATE_FORMAT(CalculationDate, '%Y-%m')
      ORDER BY calculation_month")->fetchAll();

    $members = $pdo->query("SELECT m.MemberID, m.FirstName, m.LastName,
        GREATEST(0, COALESCE(w.akiba, 0) - COALESCE(x.withdrawals, 0)) AS contribution,
        COALESCE(a.InterestBalance, 0) AS interest,
        a.LastCalculatedDate AS last_day
      FROM members m
      LEFT JOIN (SELECT MemberID, SUM(AkibaAmount) AS akiba FROM SaccoWallets GROUP BY MemberID) w ON w.MemberID = m.MemberID
      LEFT JOIN (SELECT MemberID, SUM(Amount) AS withdrawals FROM withdrawals GROUP BY MemberID) x ON x.MemberID = m.MemberID
      LEFT JOIN akiba_interest_accounts a ON a.MemberID = m.MemberID
      WHERE m.Status <> 'Deleted'
      ORDER BY m.LastName, m.FirstName")->fetchAll();

    $lastCalculated = $pdo->query('SELECT MAX(LastCalculatedDate) FROM akiba_interest_accounts')->fetchColumn() ?: null;
} catch (Throwable $error) {
    error_log('Akiba interest admin page load failed: ' . $error->getMessage());
    $pageError = 'Akiba interest data could not be loaded. Apply database/akiba_interest_migration.sql or run the complete database setup SQL, then reload this page.';
}

function ai_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$maxMonthlyInterest = 1.0;
foreach ($monthly as $monthRow) {
    $maxMonthlyInterest = max($maxMonthlyInterest, (float)$monthRow['interest']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Akiba Interest | Admin</title>
  <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="../assets/vendor/bootstrap-icons/bootstrap-icons.css" rel="stylesheet">
  <link href="admin.css" rel="stylesheet">
  <style>
    .ai-card{border:0;box-shadow:0 8px 24px #15352212}
    .ai-bar{height:18px;background:#087a43;border-radius:4px;min-width:2px}
    .ai-row{display:grid;grid-template-columns:90px minmax(40px,1fr) 150px;gap:12px;align-items:center;margin:10px 0}
  </style>
</head>
<body>
  <?php admin_header('akiba_interest', 'Akiba interest and contribution analysis'); ?>
  <main class="container-fluid admin-shell py-4">
    <?php if ($message !== ''): ?><div class="alert alert-<?= ai_e($messageType) ?>" role="alert"><?= ai_e($message) ?></div><?php endif; ?>
    <?php if ($pageError !== ''): ?><div class="alert alert-danger" role="alert"><?= ai_e($pageError) ?></div><?php endif; ?>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
      <div><h1 class="h3 fw-bold mb-1">Akiba Interest Analysis</h1><p class="text-muted mb-0">Current annual rate: <?= number_format($interestRate, 4) ?>% · Last calculated: <?= ai_e($lastCalculated ?: 'Not run yet') ?></p></div>
      <?php if ($isAdmin && $pageError === ''): ?>
        <form method="post" action="akiba_interest" onsubmit="return confirm('Run the Akiba end-of-day interest calculation now? The daily ledger prevents duplicate interest for the same date.');">
          <input type="hidden" name="action" value="run_akiba_eod">
          <input type="hidden" name="csrf_token" value="<?= ai_e($_SESSION['akiba_eod_csrf']) ?>">
          <button class="btn btn-success" type="submit"><i class="bi bi-calculator me-1"></i> Run Akiba EOD now</button>
        </form>
      <?php endif; ?>
    </div>

    <div class="row g-3 mb-4">
      <?php foreach ([['Total interest earned', $totals['interest_total']], ['Total net contributions', $totals['contribution_total']], ['Total Akiba balance', $totals['balance_total']]] as [$label, $value]): ?>
        <div class="col-md-4"><div class="card ai-card h-100"><div class="card-body"><div class="text-muted small"><?= ai_e($label) ?></div><div class="h3 fw-bold mb-0">KES <?= number_format((float)$value, 2) ?></div></div></div></div>
      <?php endforeach; ?>
    </div>

    <section class="card ai-card mb-4"><div class="card-body">
      <h2 class="h5 fw-bold">Monthly interest earned</h2><p class="small text-muted">Posted interest by calculation month, for the last 12 months.</p>
      <?php if (!$monthly): ?><p class="text-muted mb-0">No interest calculations have been posted yet.</p><?php else: foreach ($monthly as $row): ?>
        <div class="ai-row"><strong><?= ai_e($row['calculation_month']) ?></strong><div class="ai-bar" style="width:<?= number_format(max(1, ((float)$row['interest'] / $maxMonthlyInterest) * 100), 2, '.', '') ?>%" title="KES <?= number_format((float)$row['interest'], 2) ?>"></div><span class="text-end">KES <?= number_format((float)$row['interest'], 2) ?></span></div>
      <?php endforeach; endif; ?>
    </div></section>

    <section class="card ai-card"><div class="card-body"><h2 class="h5 fw-bold">Member Akiba balances</h2><div class="table-responsive"><table class="table table-hover align-middle" data-admin-table-tools="true">
      <thead><tr><th>Member ID</th><th>Member</th><th class="text-end">Contributions</th><th class="text-end">Interest earned</th><th class="text-end">Total balance</th><th>Last calculated</th></tr></thead>
      <tbody><?php if (!$members): ?><tr><td colspan="6" class="text-center text-muted">No member balances found.</td></tr><?php else: foreach ($members as $member): ?>
        <tr><td><?= ai_e($member['MemberID']) ?></td><td><?= ai_e($member['FirstName'] . ' ' . $member['LastName']) ?></td><td class="text-end">KES <?= number_format((float)$member['contribution'], 2) ?></td><td class="text-end">KES <?= number_format((float)$member['interest'], 2) ?></td><td class="text-end fw-bold">KES <?= number_format((float)$member['contribution'] + (float)$member['interest'], 2) ?></td><td><?= ai_e($member['last_day'] ?: 'Not calculated') ?></td></tr>
      <?php endforeach; endif; ?></tbody>
    </table></div></div></section>
  </main>
<script src="table_tools.js"></script>
</body>
</html>
