<?php

require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/MemberService.php';
require_once __DIR__ . '/../classes/SimplePdfTable.php';
require_once __DIR__ . '/admin_layout.php';

Auth::requireAdmin();

$message = '';
$messageType = 'info';
Auth::startSession();
if (!empty($_SESSION['flash_message'])) {
    $message = (string)$_SESSION['flash_message'];
    $messageType = (string)($_SESSION['flash_message_type'] ?? 'info');
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}
$search = trim($_GET['search'] ?? '');
$statusFilter = (string)($_GET['status'] ?? 'Active');
if (!in_array($statusFilter, ['Active', 'Pending', 'Suspended', 'Deleted'], true)) $statusFilter = 'Active';
$allowedLimits = [10, 20, 50];
$rowLimit = (int)($_GET['limit'] ?? 10);
if (!in_array($rowLimit, $allowedLimits, true)) {
    $rowLimit = 10;
}
$currentPage = max(1, (int)($_GET['page'] ?? 1));
$adminRole = Auth::adminRole();
$isAdmin = $adminRole === 'admin';

try {
    $pdo = Database::connection();
    $pdo->query('SELECT 1 FROM members LIMIT 1');
    $pdo->query('SELECT 1 FROM deposits LIMIT 1');
    $pdo->query('SELECT 1 FROM member_transactions LIMIT 1');
    $pdo->query('SELECT 1 FROM SaccoWallets LIMIT 1');
    $pdo->query('SELECT 1 FROM deleted_members LIMIT 1');
    $pdo->query('SELECT 1 FROM member_penalties LIMIT 1');
    $memberStatusEnum = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'members' AND COLUMN_NAME = 'Status'")->fetchColumn();
    if (!str_contains($memberStatusEnum, "'Deleted'")) {
        throw new RuntimeException('The members.Status column needs the deleted member archive migration.');
    }
} catch (Throwable $error) {
    error_log('Admin dashboard setup error: ' . $error->getMessage());
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
      <meta charset="utf-8">
      <meta name="viewport" content="width=device-width, initial-scale=1">
      <title>Admin Setup Required | Mashirikiano SACCO</title>
      <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
    </head>
    <body style="background:#f3f6fa;">
      <main class="container py-5">
        <section class="card border-0 shadow-sm">
          <div class="card-body p-4">
            <h1 class="h4 fw-bold">Admin setup is not complete</h1>
            <p class="text-muted">The admin login worked, but the dashboard cannot load because the database schema is missing or not fully migrated.</p>
            <div class="alert alert-warning">
              <?= htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8') ?>
            </div>
            <p>Run the listed migrations in phpMyAdmin, then reload this page:</p>
            <pre class="bg-light p-3 rounded">database/financial_workflow_migration.sql</pre>
            <pre class="bg-light p-3 rounded">database/member_next_of_kin_and_deletion_migration.sql
database/member_penalties_migration.sql
database/member_archive_preserve_migration.sql</pre>
            <p class="mb-0">If the migration keeps failing, open the migration file and run the required table SQL manually.</p>
          </div>
        </section>
      </main>
    </body>
    </html>
    <?php
    exit;
}


[$members, $memberTransactions, $totalMembers, $totalPages, $currentPage] = loadMembers($pdo, $search, $rowLimit, $currentPage, $statusFilter);
$deletedMembers = [];
if ($statusFilter === 'Deleted') {
    $deletedStmt = $pdo->prepare('SELECT DeletedMemberID, MemberID, NationalID, FirstName, LastName, PrimaryNumber, Status, DeletedAt FROM deleted_members WHERE (? = "" OR MemberID LIKE ? OR FirstName LIKE ? OR LastName LIKE ? OR CONCAT(FirstName, " ", LastName) LIKE ? OR NationalID LIKE ?) ORDER BY DeletedAt DESC');
    $likeSearch = '%' . $search . '%';
    $deletedStmt->execute([$search, $likeSearch, $likeSearch, $likeSearch, $likeSearch, $likeSearch]);
    $deletedMembers = $deletedStmt->fetchAll(PDO::FETCH_ASSOC);
}

if (($_GET['download'] ?? '') === 'pdf') {
    $pdfMembers = loadMembersForPdf($pdo, $search, $statusFilter);
    SimplePdfTable::download(
        'members-report.pdf',
        'Members Report',
        ['MemberID', 'Name', 'Phone', 'Email', 'NationalID', 'Status', 'Deposit Bal.', 'Created', 'Current Akiba', 'Ushirika Amount'],
        array_map(static function (array $member): array {
            return [
                (string)$member['MemberID'],
                trim($member['FirstName'] . ' ' . $member['LastName']),
                (string)$member['PrimaryNumber'],
                (string)($member['Email'] ?: 'Not provided'),
                (string)$member['NationalID'],
                (string)$member['Status'],
                number_format((float)($member['Balance'] ?? 0), 2),
                (string)$member['CreatedAt'],
                number_format((float)$member['CurrentAkiba'], 2),
                number_format((float)$member['UshirikaAmount'], 2),
            ];
        }, $pdfMembers),
        [50, 90, 100, 100, 70, 55, 70, 85, 80, 80]
    );
}

if (($_GET['ajax'] ?? '') === 'members') {
    header('Content-Type: application/json');
    echo json_encode([
        'rows' => renderMemberRows($members),
        'modals' => renderMemberModals($members, $memberTransactions),
        'count' => count($members),
        'total' => $totalMembers,
        'page' => $currentPage,
        'totalPages' => $totalPages,
        'pagination' => renderPagination($currentPage, $totalPages),
        'summary' => memberResultSummary(count($members), $totalMembers, $currentPage, $rowLimit),
    ]);
    exit;
}

$stats = $pdo->query(
    "SELECT
        COUNT(*) AS TotalMembers,
        SUM(CASE WHEN Status = 'Active' THEN 1 ELSE 0 END) AS ActiveMembers,
        SUM(CASE WHEN Status = 'Suspended' THEN 1 ELSE 0 END) AS SuspendedMembers,
        SUM(CASE WHEN Status = 'Pending' THEN 1 ELSE 0 END) AS PendingMembers
     FROM members"
)->fetch();

$contributionStats = $pdo->query(
    "SELECT COALESCE(SUM(Amount), 0) AS TotalContributions, COUNT(*) AS ContributionCount
     FROM member_transactions
     WHERE TransactionType = 'contribution'"
)->fetch();

$depositStats = $pdo->query(
    'SELECT COALESCE(SUM(PaidAmount), 0) AS TotalDeposits, COALESCE(SUM(Balance), 0) AS TotalDepositBalance
     FROM deposits'
)->fetch();
$penaltyStats = $pdo->query('SELECT COALESCE(SUM(Amount), 0) AS Assessed, COALESCE(SUM(PaidAmount), 0) AS Collected FROM member_penalties')->fetch();

$pendingContributions = $pdo->query(
    'SELECT AccountNumber, FirstName, LastName, MSISDN, COUNT(*) AS ContributionCount, SUM(Amount) AS TotalAmount
     FROM member_transactions
     WHERE MemberID IS NULL AND TransactionType = "contribution"
     GROUP BY AccountNumber, FirstName, LastName, MSISDN
     ORDER BY MAX(CreatedAt) DESC'
)->fetchAll();

$downloadMembersParams = $_GET;
unset($downloadMembersParams['ajax'], $downloadMembersParams['page'], $downloadMembersParams['limit']);
$downloadMembersParams['download'] = 'pdf';
$downloadMembersParams['search'] = $search;

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function loadMembers(PDO $pdo, string $search, int $limit, int $page, string $status): array
{
    if ($status === 'Deleted') return [[], [], 0, 1, 1];
    $whereSql = 'WHERE m.Status = :status';
    $params = [':status' => $status];

    if ($search !== '') {
        $searchColumns = ['m.MemberID', 'm.FirstName', 'm.LastName', "CONCAT(m.FirstName, ' ', m.LastName)", 'm.PrimaryNumber', 'm.Email', 'm.NationalID'];
        $searchConditions = [];
        foreach ($searchColumns as $index => $column) {
            $key = ':search' . $index;
            $searchConditions[] = $column . ' LIKE ' . $key;
            $params[$key] = '%' . $search . '%';
        }
        $whereSql .= ' AND (' . implode(' OR ', $searchConditions) . ')';
    }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM members m {$whereSql}");
    $countStmt->execute($params);
    $totalMembers = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalMembers / $limit));
    $page = min(max(1, $page), $totalPages);
    $offset = ($page - 1) * $limit;

    $stmt = $pdo->prepare(
        "SELECT m.*, d.RequiredAmount, d.PaidAmount, d.Balance, d.Status AS DepositStatus,
            GREATEST(0.00, COALESCE(wallets.AkibaAmount, 0) - COALESCE(withdrawals.TotalWithdrawals, 0)) AS CurrentAkiba,
            COALESCE(wallets.UshirikaAmount, 0) AS UshirikaAmount
         FROM members m
         LEFT JOIN deposits d ON d.MemberID = m.MemberID
         LEFT JOIN (
            SELECT MemberID, SUM(AkibaAmount) AS AkibaAmount, SUM(UshirikaAmount) AS UshirikaAmount
            FROM SaccoWallets
            WHERE MemberID IS NOT NULL
            GROUP BY MemberID
         ) wallets ON wallets.MemberID = m.MemberID
         LEFT JOIN (
            SELECT MemberID, SUM(Amount) AS TotalWithdrawals
            FROM withdrawals
            GROUP BY MemberID
         ) withdrawals ON withdrawals.MemberID = m.MemberID
         {$whereSql}
         ORDER BY m.FirstName ASC, m.LastName ASC, m.MemberID ASC
         LIMIT {$limit} OFFSET {$offset}"
    );
    $stmt->execute($params);
    $members = $stmt->fetchAll();
    $memberTransactions = [];

    if ($members) {
        $memberIds = array_column($members, 'MemberID');
        $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
        $transactionsStmt = $pdo->prepare(
            "SELECT *
             FROM member_transactions
             WHERE MemberID IN ({$placeholders})
             ORDER BY COALESCE(TranTime, CreatedAt) DESC"
        );
        $transactionsStmt->execute($memberIds);

        foreach ($transactionsStmt->fetchAll() as $transaction) {
            $memberId = (string)$transaction['MemberID'];
            if (!isset($memberTransactions[$memberId])) {
                $memberTransactions[$memberId] = [];
            }
            $memberTransactions[$memberId][] = $transaction;
        }
    }

    return [$members, $memberTransactions, $totalMembers, $totalPages, $page];
}

function loadMembersForPdf(PDO $pdo, string $search, string $status): array
{
    if ($status === 'Deleted') return [];
    $whereSql = 'WHERE m.Status = :status';
    $params = [':status' => $status];

    if ($search !== '') {
        $searchColumns = ['m.MemberID', 'm.FirstName', 'm.LastName', "CONCAT(m.FirstName, ' ', m.LastName)", 'm.PrimaryNumber', 'm.Email', 'm.NationalID'];
        $searchConditions = [];
        foreach ($searchColumns as $index => $column) {
            $key = ':search' . $index;
            $searchConditions[] = $column . ' LIKE ' . $key;
            $params[$key] = '%' . $search . '%';
        }
        $whereSql .= ' AND (' . implode(' OR ', $searchConditions) . ')';
    }

    $stmt = $pdo->prepare(
        "SELECT m.*, d.Balance,
            GREATEST(0.00, COALESCE(wallets.AkibaAmount, 0) - COALESCE(withdrawals.TotalWithdrawals, 0)) AS CurrentAkiba,
            COALESCE(wallets.UshirikaAmount, 0) AS UshirikaAmount
         FROM members m
         LEFT JOIN deposits d ON d.MemberID = m.MemberID
         LEFT JOIN (
            SELECT MemberID, SUM(AkibaAmount) AS AkibaAmount, SUM(UshirikaAmount) AS UshirikaAmount
            FROM SaccoWallets
            WHERE MemberID IS NOT NULL
            GROUP BY MemberID
         ) wallets ON wallets.MemberID = m.MemberID
         LEFT JOIN (
            SELECT MemberID, SUM(Amount) AS TotalWithdrawals
            FROM withdrawals
            GROUP BY MemberID
         ) withdrawals ON withdrawals.MemberID = m.MemberID
         {$whereSql}
         ORDER BY m.FirstName ASC, m.LastName ASC, m.MemberID ASC"
    );
    $stmt->execute($params);

    return $stmt->fetchAll();
}

function renderMemberRows(array $members): string
{
    ob_start();
    foreach ($members as $member): ?>
      <tr>
        <td class="member-id"><?= e($member['MemberID']) ?></td>
        <td><?= e($member['FirstName'] . ' ' . $member['LastName']) ?></td>
        <td><?= e($member['PrimaryNumber']) ?></td>
        <td><?= e($member['Email'] ?: 'Not provided') ?></td>
        <td><?= e($member['NationalID']) ?></td>
        <td><span class="badge text-bg-<?= $member['Status'] === 'Active' ? 'success' : ($member['Status'] === 'Suspended' ? 'danger' : 'secondary') ?>"><?= e($member['Status']) ?></span></td>
        <td><?= number_format((float)($member['Balance'] ?? 0), 2) ?></td>
        <td><?= e($member['CreatedAt']) ?></td>
        <td class="text-end fw-semibold wallet-akiba"><?= number_format((float)$member['CurrentAkiba'], 2) ?></td>
        <td class="text-end fw-semibold wallet-ushirika"><?= number_format((float)$member['UshirikaAmount'], 2) ?></td>
        <td class="actions-cell text-end">
          <a href="edit_member.php?id=<?= urlencode($member['MemberID']) ?>">Edit</a>
          <?php if (in_array($member['Status'], ['Pending', 'Suspended'], true) && Auth::adminRole() === 'admin'): ?>
            <form method="post" action="delete_member.php" class="d-inline" onsubmit="return confirm('Confirm deletion: this will move this <?= e($member['Status']) ?> member to Deleted Members. Continue?');"><input type="hidden" name="member_id" value="<?= e($member['MemberID']) ?>"><button class="btn btn-link btn-sm text-danger p-0 ms-2" type="submit">Delete</button></form>
          <?php endif; ?>
          <a href="#" data-bs-toggle="modal" data-bs-target="#memberTransactions<?= e($member['MemberID']) ?>">Transactions</a>
        </td>
      </tr>
    <?php endforeach;

    if (!$members): ?>
      <tr><td colspan="11" class="text-muted">No members match that name or MemberID.</td></tr>
    <?php endif;

    return trim((string)ob_get_clean());
}

function renderMemberModals(array $members, array $memberTransactions): string
{
    ob_start();
    foreach ($members as $member): ?>
      <div class="modal fade" id="memberTransactions<?= e($member['MemberID']) ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
          <div class="modal-content">
            <div class="modal-header">
              <div>
                <h3 class="modal-title h5">Transactions for <?= e($member['MemberID']) ?></h3>
                <div class="small text-muted"><?= e($member['FirstName'] . ' ' . $member['LastName']) ?></div>
              </div>
              <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
              <div class="d-flex flex-wrap justify-content-between gap-3 mb-3">
                <div>
                  <div class="text-muted small">Transaction Records</div>
                  <div class="h4 fw-bold"><?= count($memberTransactions[$member['MemberID']] ?? []) ?></div>
                </div>
              </div>
              <div class="table-responsive">
                <table class="table align-middle admin-report-table" data-admin-table-tools="true">
                  <thead><tr><th>Reference</th><th>Date &amp; Time</th><th>Type</th><th>Description</th><th>Phone</th><th class="text-end">Amount</th></tr></thead>
                  <tbody>
                    <?php foreach (($memberTransactions[$member['MemberID']] ?? []) as $transaction): ?>
                      <?php
                        $category = trim((string)($transaction['TransactionCategory'] ?? ''));
                        $transactionType = $category !== '' ? $category : (string)($transaction['TransactionType'] ?? 'transaction');
                        $transactionType = ucwords(str_replace(['_', '-'], ' ', $transactionType));
                      ?>
                      <tr>
                        <td><?= e(($transaction['Reference'] ?? '') ?: ($transaction['TranID'] ?? '')) ?></td>
                        <td><?= e(($transaction['TranTime'] ?? '') ?: ($transaction['CreatedAt'] ?? '')) ?></td>
                        <td><?= e($transactionType) ?></td>
                        <td><?= e(($transaction['Description'] ?? '') ?: '—') ?></td>
                        <td><?= e($transaction['MSISDN'] ?? '') ?></td>
                        <td class="text-end"><?= number_format((float)$transaction['Amount'], 2) ?></td>
                      </tr>
                    <?php endforeach; ?>
                    <?php if (empty($memberTransactions[$member['MemberID']])): ?>
                      <tr><td colspan="6" class="text-muted">No transactions found for this member.</td></tr>
                    <?php endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach;

    return trim((string)ob_get_clean());
}

function memberResultSummary(int $visibleCount, int $totalMembers, int $page, int $limit): string
{
    if ($totalMembers === 0) {
        return '0 members found';
    }

    $start = (($page - 1) * $limit) + 1;
    $end = $start + $visibleCount - 1;

    return "Showing {$start}-{$end} of {$totalMembers} member" . ($totalMembers === 1 ? '' : 's');
}

function renderPagination(int $currentPage, int $totalPages): string
{
    if ($totalPages <= 1) {
        return '';
    }

    ob_start(); ?>
      <nav aria-label="Members pages">
        <ul class="pagination pagination-sm mb-0">
          <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="#" data-page="<?= max(1, $currentPage - 1) ?>">Previous</a>
          </li>
          <?php for ($page = 1; $page <= $totalPages; $page++): ?>
            <li class="page-item <?= $page === $currentPage ? 'active' : '' ?>">
              <a class="page-link" href="#" data-page="<?= $page ?>"><?= $page ?></a>
            </li>
          <?php endfor; ?>
          <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="#" data-page="<?= min($totalPages, $currentPage + 1) ?>">Next</a>
          </li>
        </ul>
      </nav>
    <?php return trim((string)ob_get_clean());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Admin Dashboard | Mashirikiano SACCO</title>
  <link rel="icon" type="image/x-icon" href="../assets/img/logo.png">
  <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="admin.css?v=20261120-6" rel="stylesheet">
  <style>
    .member-id { font-weight: 700; color: #0b3b66; }
    .search-row .form-control, .search-row .form-select { min-height: 44px; }
    .actions-cell { white-space: nowrap; min-width: 132px; }
    .actions-cell a { color: #0b5ed7; font-weight: 600; text-decoration: none; margin-right: 12px; }
    .actions-cell a:hover { text-decoration: underline; }
    @media (max-width: 767px) { .table { min-width: 1120px; } }
  </style>
</head>
<body>
  <?php admin_header('members_' . strtolower($statusFilter), 'Member Management'); ?>

  <main class="container-fluid admin-shell py-4">
    <?php if ($message): ?>
      <div class="alert alert-<?= e($messageType) ?>" role="alert"><?= e($message) ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Total Members</div><div class="h3 fw-bold mb-0"><?= (int)$stats['TotalMembers'] ?></div></div></div>
      </div>
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Active Members</div><div class="h3 fw-bold mb-0"><?= (int)$stats['ActiveMembers'] ?></div></div></div>
      </div>
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Pending Members</div><div class="h3 fw-bold mb-0"><?= (int)$stats['PendingMembers'] ?></div></div></div>
      </div>
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Total Contributions</div><div class="h3 fw-bold mb-0"><?= number_format((float)$contributionStats['TotalContributions'], 2) ?></div></div></div>
      </div>
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Total Deposits</div><div class="h3 fw-bold mb-0"><?= number_format((float)$depositStats['TotalDeposits'], 2) ?></div></div></div>
      </div>
      <div class="col-md-4 col-xl">
        <div class="card metric h-100"><div class="card-body"><div class="text-muted small">Penalty Collected</div><div class="h3 fw-bold mb-0">KES <?= number_format((float)$penaltyStats['Collected'], 2) ?></div><div class="small text-muted">Assessed: KES <?= number_format((float)$penaltyStats['Assessed'], 2) ?></div></div></div>
      </div>
    </div>

    <section class="card panel mb-4">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
          <h2 class="h5 fw-bold mb-0"><?= e($statusFilter) ?> Members</h2>
          <form method="get" id="memberSearchForm" class="row g-2 search-row flex-grow-1 justify-content-end">
            <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
            <div class="col-lg-5">
              <input class="form-control" id="memberSearch" name="search" value="<?= e($search) ?>" placeholder="Search name, Member ID, phone, email, or National ID" autocomplete="off">
            </div>
            <div class="col-lg-2">
              <select class="form-select" id="rowLimit" name="limit">
                <?php foreach ($allowedLimits as $limitOption): ?>
                  <option value="<?= (int)$limitOption ?>" <?= $rowLimit === $limitOption ? 'selected' : '' ?>><?= (int)$limitOption ?> rows</option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-lg-1">
              <button class="btn btn-primary w-100" type="submit">Search</button>
            </div>
            <div class="col-lg-2">
              <a class="btn btn-outline-primary w-100" id="downloadMembersPdf" href="members.php?<?= e(http_build_query($downloadMembersParams)) ?>">Download PDF</a>
            </div>
            <div class="col-lg-1">
              <a class="btn btn-outline-secondary w-100" href="members.php">Clear</a>
            </div>
          </form>
        </div>
        <?php if ($statusFilter !== 'Deleted'): ?>
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
          <div class="text-muted small" id="memberResultSummary"><?= e(memberResultSummary(count($members), $totalMembers, $currentPage, $rowLimit)) ?></div>
          <div id="memberPagination">
            <?= renderPagination($currentPage, $totalPages) ?>
          </div>
        </div>
        <?php endif; ?>
        <div class="table-responsive">
          <?php if ($statusFilter === 'Deleted'): ?>
          <table class="table align-middle admin-report-table" data-admin-table-tools="true">
            <thead><tr><th>MemberID</th><th>Name</th><th>National ID</th><th>Phone</th><th>Previous Status</th><th>Deleted At</th><th>Penalty on Restore (KES)</th><th>Reason</th><th>Action</th></tr></thead>
            <tbody>
              <?php foreach ($deletedMembers as $deleted): ?>
                <tr>
                  <td><?= e($deleted['MemberID']) ?></td><td><?= e($deleted['FirstName'] . ' ' . $deleted['LastName']) ?></td>
                  <td><?= e($deleted['NationalID']) ?></td><td><?= e($deleted['PrimaryNumber']) ?></td>
                  <td><?= e($deleted['Status']) ?></td><td><?= e($deleted['DeletedAt']) ?></td>
                  <?php $restoreFormId = 'restore-' . (int)$deleted['DeletedMemberID']; ?>
                  <td><input class="form-control form-control-sm" form="<?= e($restoreFormId) ?>" type="number" name="penalty_amount" min="0" step="0.01" value="0.00" required aria-label="Penalty amount"></td>
                  <td><input class="form-control form-control-sm" form="<?= e($restoreFormId) ?>" type="text" name="penalty_reason" maxlength="255" placeholder="Optional reason"></td>
                  <td><form id="<?= e($restoreFormId) ?>" method="post" action="restore_member.php" onsubmit="return confirm('Restore this member as Active and record the penalty?');"><input type="hidden" name="deleted_member_id" value="<?= (int)$deleted['DeletedMemberID'] ?>"><button class="btn btn-sm btn-success" type="submit">Confirm restore</button></form></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$deletedMembers): ?><tr><td colspan="9" class="text-muted">No deleted members found.</td></tr><?php endif; ?>
            </tbody>
          </table>
          <?php else: ?>
          <table class="table align-middle admin-report-table">
            <thead><tr><th>MemberID</th><th>Full Name</th><th>Phone</th><th>Email</th><th>NationalID</th><th>Status</th><th>Deposit Balance</th><th>CreatedAt</th><th class="text-end wallet-akiba">Current Akiba</th><th class="text-end wallet-ushirika">Ushirika Amount</th><th class="text-end">Actions</th></tr></thead>
            <tbody id="membersTableBody">
              <?= renderMemberRows($members) ?>
            </tbody>
          </table>
          <?php endif; ?>
        </div>
      </div>
    </section>

    <section class="card panel">
      <div class="card-body">
        <h2 class="h5 fw-bold mb-3">Unmatched Contribution Summaries</h2>
        <div class="table-responsive">
          <table class="table align-middle admin-report-table" data-admin-table-tools="true">
            <thead><tr><th>Account Number</th><th>Name</th><th>Phone</th><th>Records</th><th class="text-end">Total</th></tr></thead>
            <tbody>
              <?php foreach ($pendingContributions as $row): ?>
                <tr>
                  <td><?= e($row['AccountNumber']) ?></td>
                  <td><?= e(trim($row['FirstName'] . ' ' . $row['LastName'])) ?></td>
                  <td><?= e($row['MSISDN']) ?></td>
                  <td><?= (int)$row['ContributionCount'] ?></td>
                  <td class="text-end"><?= number_format((float)$row['TotalAmount'], 2) ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$pendingContributions): ?>
                <tr><td colspan="5" class="text-muted">No unmatched contributions.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </main>

  <div id="memberTransactionModals">
    <?= renderMemberModals($members, $memberTransactions) ?>
  </div>

  <script src="../assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
  <script>
    const memberSearchForm = document.getElementById('memberSearchForm');
    const memberSearch = document.getElementById('memberSearch');
    const rowLimit = document.getElementById('rowLimit');
    const membersTableBody = document.getElementById('membersTableBody');
    const memberTransactionModals = document.getElementById('memberTransactionModals');
    const memberResultSummary = document.getElementById('memberResultSummary');
    const memberPagination = document.getElementById('memberPagination');
    let activeController = null;
    let currentPage = <?= (int)$currentPage ?>;

    if (memberSearchForm && membersTableBody) {
    function updateMembers(page = currentPage) {
      if (activeController) {
        activeController.abort();
      }

      activeController = new AbortController();
      currentPage = Math.max(1, parseInt(page, 10) || 1);
      const params = new URLSearchParams(window.location.search);
      params.set('ajax', 'members');
      params.set('search', memberSearch.value);
      params.set('limit', rowLimit.value);
      params.set('page', currentPage);

      fetch(`members.php?${params.toString()}`, {
        credentials: 'same-origin',
        signal: activeController.signal
      })
        .then(function (response) {
          if (!response.ok) {
            throw new Error('Member search failed');
          }
          return response.json();
        })
        .then(function (data) {
          membersTableBody.innerHTML = data.rows;
          memberTransactionModals.innerHTML = data.modals;
          if (window.adminEnhanceTableTools) {
            window.adminEnhanceTableTools(memberTransactionModals);
          }
          memberResultSummary.textContent = data.summary;
          memberPagination.innerHTML = data.pagination;
          currentPage = data.page;

          const url = new URL(window.location.href);
          if (memberSearch.value) {
            url.searchParams.set('search', memberSearch.value);
          } else {
            url.searchParams.delete('search');
          }
          url.searchParams.set('limit', rowLimit.value);
          url.searchParams.set('page', currentPage);
          window.history.replaceState({}, '', url);

          const downloadUrl = new URL(window.location.href);
          downloadUrl.searchParams.set('download', 'pdf');
          downloadUrl.searchParams.delete('ajax');
          downloadUrl.searchParams.delete('page');
          downloadUrl.searchParams.delete('limit');
          if (memberSearch.value) {
            downloadUrl.searchParams.set('search', memberSearch.value);
          } else {
            downloadUrl.searchParams.delete('search');
          }
          document.getElementById('downloadMembersPdf').href = downloadUrl.toString();
        })
        .catch(function (error) {
          if (error.name !== 'AbortError') {
            membersTableBody.innerHTML = '<tr><td colspan="11" class="text-danger">Unable to load members right now.</td></tr>';
          }
        });
    }

    memberSearchForm.addEventListener('submit', function (event) {
      event.preventDefault();
      updateMembers(1);
    });

    rowLimit.addEventListener('change', function () {
      updateMembers(1);
    });

    memberPagination.addEventListener('click', function (event) {
      const link = event.target.closest('[data-page]');
      if (!link || link.parentElement.classList.contains('disabled') || link.parentElement.classList.contains('active')) {
        return;
      }

      event.preventDefault();
      updateMembers(link.dataset.page);
    });
    }
  </script>
<script src="table_tools.js"></script>
</body>
</html>
