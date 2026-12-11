<?php

require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/admin_layout.php';

Auth::requireAdmin();
Auth::startSession();

$pdo = Database::connection();
if (empty($_SESSION['manual_transaction_csrf'])) {
    $_SESSION['manual_transaction_csrf'] = bin2hex(random_bytes(32));
}
$message = '';
$messageType = 'info';

if (isset($_SESSION['flash_message'])) {
    $message = (string)$_SESSION['flash_message'];
    $messageType = (string)($_SESSION['flash_message_type'] ?? 'info');
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_manual_transaction'])) {
    try {
        if (!hash_equals((string)$_SESSION['manual_transaction_csrf'], (string)($_POST['csrf_token'] ?? ''))) {
            throw new RuntimeException('Your session validation expired. Reload the page and try again.');
        }
        $memberId = trim((string)($_POST['member_id'] ?? ''));
        $amountInput = trim((string)($_POST['amount'] ?? ''));
        $amount = filter_var($amountInput, FILTER_VALIDATE_FLOAT);
        $reference = trim((string)($_POST['reference'] ?? ''));
        $description = trim((string)($_POST['description'] ?? ''));
        $tranDate = trim((string)($_POST['transaction_date'] ?? date('Y-m-d')));
        if ($memberId === '') {
            throw new InvalidArgumentException('Select a member before recording a transaction.');
        }
        if ($amount === false || $amount <= 0 || round((float)$amount, 2) != (float)$amount) {
            throw new InvalidArgumentException('Enter a valid amount greater than zero with no more than two decimal places.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tranDate) || !checkdate((int)substr($tranDate, 5, 2), (int)substr($tranDate, 8, 2), (int)substr($tranDate, 0, 4))) {
            throw new InvalidArgumentException('Enter a valid transaction date.');
        }

        $pdo->beginTransaction();
        $memberStmt = $pdo->prepare("SELECT MemberID, NationalID, FirstName, LastName, PrimaryNumber FROM members WHERE MemberID = :member_id AND Status = 'Active' LIMIT 1 FOR UPDATE");
        $memberStmt->execute([':member_id' => $memberId]);
        $member = $memberStmt->fetch(PDO::FETCH_ASSOC);
        if (!$member) {
            throw new RuntimeException('The selected active member could not be found.');
        }

        // A random numeric suffix keeps the required MANUAL+digits format while avoiding collisions across concurrent admins.
        do {
            $tranId = 'MANUAL' . random_int(100000000, 999999999);
            $exists = $pdo->prepare('SELECT 1 FROM member_transactions WHERE TranID = :tran_id LIMIT 1');
            $exists->execute([':tran_id' => $tranId]);
        } while ($exists->fetchColumn());

        $tranTime = $tranDate . ' ' . date('H:i:s');
        $ledger = $pdo->prepare("INSERT INTO member_transactions
            (TranID, MemberID, AccountNumber, FirstName, LastName, MSISDN, Amount, TransactionType, TransactionCategory, Reference, Description, TranTime)
            VALUES (:tran_id, :member_id, :account_number, :first_name, :last_name, :phone, :amount, 'contribution', 'monthly_contribution', :reference, :description, :tran_time)");
        $ledger->execute([
            ':tran_id' => $tranId,
            ':member_id' => $member['MemberID'],
            ':account_number' => $member['NationalID'],
            ':first_name' => $member['FirstName'],
            ':last_name' => $member['LastName'],
            ':phone' => $member['PrimaryNumber'],
            ':amount' => number_format((float)$amount, 2, '.', ''),
            ':reference' => $reference !== '' ? $reference : $tranId,
            ':description' => $description !== '' ? $description : 'Admin-recorded monthly contribution',
            ':tran_time' => $tranTime,
        ]);
        $transactionId = (int)$pdo->lastInsertId();
        $wallet = $pdo->prepare("INSERT INTO SaccoWallets
            (TransactionID, TranID, MemberID, NationalID, Amount, AkibaAmount, UshirikaAmount, CreatedAt)
            VALUES (:transaction_id, :tran_id, :member_id, :national_id, :amount, :akiba, 0.00, :created_at)");
        $wallet->execute([
            ':transaction_id' => $transactionId,
            ':tran_id' => $tranId,
            ':member_id' => $member['MemberID'],
            ':national_id' => $member['NationalID'],
            ':amount' => number_format((float)$amount, 2, '.', ''),
            ':akiba' => number_format((float)$amount, 2, '.', ''),
            ':created_at' => $tranTime,
        ]);
        $pdo->commit();

        $_SESSION['flash_message'] = sprintf('Manual transaction %s recorded for %s %s: KES %s credited to Akiba; Ushirika KES 0.00.', $tranId, $member['FirstName'], $member['LastName'], number_format((float)$amount, 2));
        $_SESSION['flash_message_type'] = 'success';
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Manual transaction error: ' . $error->getMessage());
        $_SESSION['flash_message'] = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Unable to record the manual transaction. Please check the database setup and try again.';
        $_SESSION['flash_message_type'] = 'danger';
    }
    header('Location: manual_transaction');
    exit;
}

try {
    $memberSearch = trim((string)($_GET['search'] ?? ''));
    $pageSize = (int)($_GET['per_page'] ?? 10);
    if (!in_array($pageSize, [10, 20, 50], true)) {
        $pageSize = 10;
    }
    $currentPage = max(1, (int)($_GET['page'] ?? 1));
    $where = "Status = 'Active'";
    $params = [];
    if ($memberSearch !== '') {
        $where .= " AND (MemberID LIKE :search_id OR NationalID LIKE :search_national OR FirstName LIKE :search_first OR LastName LIKE :search_last OR PrimaryNumber LIKE :search_phone OR CONCAT(FirstName, ' ', LastName) LIKE :search_name)";
        $like = '%' . $memberSearch . '%';
        $params = [':search_id' => $like, ':search_national' => $like, ':search_first' => $like, ':search_last' => $like, ':search_phone' => $like, ':search_name' => $like];
    }
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM members WHERE {$where}");
    $countStmt->execute($params);
    $filteredMemberCount = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($filteredMemberCount / $pageSize));
    $currentPage = min($currentPage, $totalPages);
    $offset = ($currentPage - 1) * $pageSize;
    $memberStmt = $pdo->prepare("SELECT MemberID, NationalID, FirstName, LastName, PrimaryNumber FROM members WHERE {$where} ORDER BY FirstName, LastName LIMIT :page_size OFFSET :offset");
    foreach ($params as $key => $value) {
        $memberStmt->bindValue($key, $value, PDO::PARAM_STR);
    }
    $memberStmt->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $memberStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $memberStmt->execute();
    $members = $memberStmt->fetchAll(PDO::FETCH_ASSOC);
    $memberTotals = $pdo->query("SELECT COUNT(*) FROM members WHERE Status = 'Active'")->fetchColumn();
    $recent = $pdo->query("SELECT t.TranID, t.FirstName, t.LastName, t.Amount, t.TranTime, t.Reference FROM member_transactions t WHERE t.TransactionCategory = 'monthly_contribution' AND t.TranID LIKE 'MANUAL%' ORDER BY t.TransactionID DESC LIMIT 15")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $error) {
    error_log('Manual transaction page load error: ' . $error->getMessage());
    $members = [];
    $memberSearch = $memberSearch ?? '';
    $pageSize = $pageSize ?? 10;
    $currentPage = $currentPage ?? 1;
    $totalPages = 1;
    $filteredMemberCount = 0;
    $memberTotals = 0;
    $recent = [];
    $message = 'Unable to load members or recent transactions. Check that the financial workflow migration has been applied.';
    $messageType = 'warning';
}

function mt_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function mt_page_url(int $page, int $pageSize, string $search): string
{
    return 'manual_transaction?' . http_build_query(['search' => $search, 'per_page' => $pageSize, 'page' => $page]);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Manual Transaction | Mashirikiano SACCO Admin</title>
  <link rel="icon" type="image/x-icon" href="../assets/img/logo.png">
  <link href="../assets/vendor/bootstrap/css/bootstrap.min.css" rel="stylesheet">
  <link href="admin.css?v=20261211-1" rel="stylesheet">
</head>
<body>
  <?php admin_header('manual_transaction', 'Record a member contribution manually'); ?>
  <main class="container-fluid admin-shell py-4">
    <?php if ($message !== ''): ?><div class="alert alert-<?= mt_e($messageType) ?>" role="alert"><?= mt_e($message) ?></div><?php endif; ?>
    <section class="card panel mb-4">
      <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
          <div><h1 class="h4 fw-bold mb-1">Manual Member Transactions</h1><p class="text-muted mb-0">Record a monthly contribution directly to Akiba. Ushirika allocation is KES 0.00.</p></div>
          <span class="badge text-bg-light border">Active members: <?= number_format((int)$memberTotals) ?></span>
        </div>
        <form method="get" action="manual_transaction" class="row g-2 align-items-end mb-3">
          <div class="col-md-7 col-lg-8"><label class="form-label" for="memberSearch">Search members</label><input class="form-control" type="search" id="memberSearch" name="search" value="<?= mt_e($memberSearch) ?>" placeholder="Name, Member ID, National ID, or phone"></div>
          <div class="col-6 col-md-3 col-lg-2"><label class="form-label" for="perPage">Rows per page</label><select class="form-select" id="perPage" name="per_page"><option value="10" <?= $pageSize === 10 ? 'selected' : '' ?>>10</option><option value="20" <?= $pageSize === 20 ? 'selected' : '' ?>>20</option><option value="50" <?= $pageSize === 50 ? 'selected' : '' ?>>50</option></select></div>
          <div class="col-6 col-md-2"><button class="btn btn-primary w-100" type="submit">Search</button></div>
        </form>
        <div class="small text-muted mb-2">Showing <?= $filteredMemberCount ? number_format($offset + 1) : 0 ?>–<?= number_format(min($offset + count($members), $filteredMemberCount)) ?> of <?= number_format($filteredMemberCount) ?> matching members</div>
        <div class="table-responsive">
          <table class="table table-hover align-middle mb-0">
            <thead><tr><th>Member</th><th>Member ID</th><th>National ID</th><th>Phone</th><th class="text-end">Action</th></tr></thead>
            <tbody>
            <?php foreach ($members as $member): ?>
              <tr>
                <td class="fw-semibold"><?= mt_e($member['FirstName'] . ' ' . $member['LastName']) ?></td>
                <td><?= mt_e($member['MemberID']) ?></td><td><?= mt_e($member['NationalID']) ?></td><td><?= mt_e($member['PrimaryNumber']) ?></td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-primary js-record" data-bs-toggle="modal" data-bs-target="#manualTransactionModal" data-member-id="<?= mt_e($member['MemberID']) ?>" data-member-name="<?= mt_e($member['FirstName'] . ' ' . $member['LastName']) ?>">Record transaction</button></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$members): ?><tr><td colspan="5" class="text-center text-muted py-4"><?= $memberSearch !== '' ? 'No members match your search.' : 'No active members found.' ?></td></tr><?php endif; ?>
            </tbody>
          </table>
        </div>
        <?php if ($totalPages > 1): ?>
          <nav class="mt-3" aria-label="Member list pages"><ul class="pagination justify-content-center flex-wrap mb-0">
            <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>"><a class="page-link" href="<?= mt_e(mt_page_url(max(1, $currentPage - 1), $pageSize, $memberSearch)) ?>" aria-label="Previous">Previous</a></li>
            <?php for ($page = 1; $page <= $totalPages; $page++): ?>
              <?php if ($page === 1 || $page === $totalPages || abs($page - $currentPage) <= 2): ?>
                <li class="page-item <?= $page === $currentPage ? 'active' : '' ?>"><a class="page-link" href="<?= mt_e(mt_page_url($page, $pageSize, $memberSearch)) ?>" <?= $page === $currentPage ? 'aria-current="page"' : '' ?>><?= $page ?></a></li>
              <?php elseif (abs($page - $currentPage) === 3): ?><li class="page-item disabled"><span class="page-link">&hellip;</span></li><?php endif; ?>
            <?php endfor; ?>
            <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>"><a class="page-link" href="<?= mt_e(mt_page_url(min($totalPages, $currentPage + 1), $pageSize, $memberSearch)) ?>" aria-label="Next">Next</a></li>
          </ul></nav>
        <?php endif; ?>
      </div>
    </section>

    <section class="card panel">
      <div class="card-body">
        <h2 class="h5 fw-bold mb-3">Recent manual contributions</h2>
        <div class="table-responsive"><table class="table table-sm table-striped align-middle mb-0">
          <thead><tr><th>Transaction ID</th><th>Member</th><th>Reference</th><th>Date</th><th class="text-end">Amount (KES)</th></tr></thead><tbody>
          <?php foreach ($recent as $item): ?><tr><td class="font-monospace"><?= mt_e($item['TranID']) ?></td><td><?= mt_e($item['FirstName'] . ' ' . $item['LastName']) ?></td><td><?= mt_e($item['Reference']) ?></td><td><?= mt_e($item['TranTime']) ?></td><td class="text-end"><?= number_format((float)$item['Amount'], 2) ?></td></tr><?php endforeach; ?>
          <?php if (!$recent): ?><tr><td colspan="5" class="text-center text-muted py-3">No manual transactions recorded yet.</td></tr><?php endif; ?>
          </tbody></table></div>
      </div>
    </section>
  </main>

  <div class="modal fade" id="manualTransactionModal" tabindex="-1" aria-labelledby="manualTransactionTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
      <form method="post" id="manualTransactionForm">
        <div class="modal-header"><h2 class="modal-title fs-5 fw-bold" id="manualTransactionTitle">Record monthly contribution</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
        <div class="modal-body">
          <p>Member: <strong id="modalMemberName"></strong></p>
          <input type="hidden" name="record_manual_transaction" value="1"><input type="hidden" name="csrf_token" value="<?= mt_e($_SESSION['manual_transaction_csrf']) ?>"><input type="hidden" name="member_id" id="modalMemberId">
          <div class="mb-3"><label for="amount" class="form-label">Amount (KES)</label><input class="form-control" type="number" id="amount" name="amount" min="0.01" step="0.01" required></div>
          <div class="mb-3"><label for="reference" class="form-label">Reference <span class="text-muted">(optional)</span></label><input class="form-control" id="reference" name="reference" maxlength="120"></div>
          <div class="mb-3"><label for="description" class="form-label">Description <span class="text-muted">(optional)</span></label><input class="form-control" id="description" name="description" maxlength="255" placeholder="Admin-recorded monthly contribution"></div>
          <div><label for="transaction_date" class="form-label">Transaction date</label><input class="form-control" type="date" id="transaction_date" name="transaction_date" value="<?= mt_e(date('Y-m-d')) ?>" required></div>
          <div class="alert alert-info mt-3 mb-0">The full amount will be credited to Akiba. Ushirika share cut: <strong>KES 0.00</strong>.</div>
        </div>
        <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Review and record</button></div>
      </form>
    </div></div>
  </div>
  <script src="../assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
  <script>
    document.querySelectorAll('.js-record').forEach(function (button) {
      button.addEventListener('click', function () {
        document.getElementById('modalMemberId').value = this.dataset.memberId;
        document.getElementById('modalMemberName').textContent = this.dataset.memberName;
      });
    });
    document.getElementById('manualTransactionForm').addEventListener('submit', function (event) {
      const amount = Number(document.getElementById('amount').value);
      const name = document.getElementById('modalMemberName').textContent;
      if (!window.confirm('Confirm recording KES ' + amount.toFixed(2) + ' for ' + name + '? The full amount goes to Akiba and KES 0.00 goes to Ushirika.')) {
        event.preventDefault();
      }
    });
  </script>
</body>
</html>
