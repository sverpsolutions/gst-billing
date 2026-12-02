<?php
$db = new mysqli('localhost', 'root', '', 'gst_billing');
if ($db->connect_error) die('DB connection failed: ' . $db->connect_error);
$db->set_charset('utf8mb4');

// SAL company only
$COMPANY_ID = 1;
$row = $db->query("SELECT prefix, invoice_start FROM companies WHERE id=$COMPANY_ID")->fetch_assoc();
$PREFIX = $row['prefix'] ?? 'SAL';

$msg = '';

// Handle re-sequence from a given bill number
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reseq_after'])) {
    $after = (int)$_POST['reseq_after'];
    $bills = $db->query("SELECT id, invoice_no_seq FROM invoices WHERE company_id=$COMPANY_ID AND invoice_no_seq>$after ORDER BY invoice_no_seq");
    if ($bills->num_rows === 0) {
        $msg = '<div class="alert err">No bills found after ' . $PREFIX . str_pad($after, 3, '0', STR_PAD_LEFT) . '</div>';
    } else {
        $db->begin_transaction();
        try {
            $nextSeq = $after + 1;
            while ($r = $bills->fetch_assoc()) {
                $newNo = $PREFIX . str_pad($nextSeq, 3, '0', STR_PAD_LEFT);
                $db->query("UPDATE invoices SET invoice_no_seq=$nextSeq, invoice_no='" . $db->real_escape_string($newNo) . "' WHERE id=" . (int)$r['id']);
                $nextSeq++;
            }
            $db->commit();
            $fixed = $nextSeq - $after - 1;
            $msg = '<div class="alert ok">Re-sequenced ' . $fixed . ' bills after ' . $PREFIX . str_pad($after, 3, '0', STR_PAD_LEFT) . ' → now ' . $PREFIX . str_pad($after+1, 3, '0', STR_PAD_LEFT) . ' to ' . $PREFIX . str_pad($nextSeq-1, 3, '0', STR_PAD_LEFT) . '</div>';
        } catch (Exception $e) {
            $db->rollback();
            $msg = '<div class="alert err">Error: ' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    }
}

// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    $del_id = (int)$_POST['delete_id'];
    $inv = $db->query("SELECT invoice_no_seq FROM invoices WHERE id=$del_id AND company_id=$COMPANY_ID")->fetch_assoc();
    if ($inv) {
        $seq = (int)$inv['invoice_no_seq'];
        $db->begin_transaction();
        try {
            $db->query("DELETE FROM payments WHERE invoice_id=$del_id");
            $db->query("DELETE FROM invoice_items WHERE invoice_id=$del_id");
            $db->query("DELETE FROM invoices WHERE id=$del_id");
            $later = $db->query("SELECT id, invoice_no_seq FROM invoices WHERE company_id=$COMPANY_ID AND invoice_no_seq>$seq ORDER BY invoice_no_seq");
            while ($r = $later->fetch_assoc()) {
                $newSeq = (int)$r['invoice_no_seq'] - 1;
                $newNo  = $PREFIX . str_pad($newSeq, 3, '0', STR_PAD_LEFT);
                $db->query("UPDATE invoices SET invoice_no_seq=$newSeq, invoice_no='" . $db->real_escape_string($newNo) . "' WHERE id=" . (int)$r['id']);
            }
            $db->commit();
            $msg = '<div class="alert ok">Bill deleted & numbers re-sequenced!</div>';
        } catch (Exception $e) {
            $db->rollback();
            $msg = '<div class="alert err">Error: ' . htmlspecialchars($e->getMessage()) . '</div>';
        }
    } else {
        $msg = '<div class="alert err">Bill not found in SAL company.</div>';
    }
}

// Fetch all SAL invoices
$invoices = $db->query("SELECT i.id, i.invoice_no, i.invoice_no_seq, i.invoice_date, i.total, i.status, i.payment_status, c.name AS cname
    FROM invoices i JOIN customers c ON c.id=i.customer_id
    WHERE i.company_id=$COMPANY_ID ORDER BY i.invoice_no_seq DESC");

// Get current max seq
$maxRow = $db->query("SELECT MAX(invoice_no_seq) AS mx FROM invoices WHERE company_id=$COMPANY_ID")->fetch_assoc();
$maxSeq = (int)($maxRow['mx'] ?? 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Bill Manager - SAL Company</title>
<style>
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:'Segoe UI',sans-serif;background:#f0f2f5;padding:20px;color:#1a202c}
.wrap{max-width:950px;margin:0 auto}
h1{font-size:22px;margin-bottom:4px}
.sub{color:#718096;font-size:13px;margin-bottom:20px}
.alert{padding:12px 16px;border-radius:8px;margin-bottom:16px;font-weight:500}
.alert.ok{background:#c6f6d5;color:#22543d;border:1px solid #9ae6b4}
.alert.err{background:#fed7d7;color:#9b2c2c;border:1px solid #feb2b2}
.alert.info{background:#bee3f8;color:#2a4365;border:1px solid #90cdf4}
.tool-box{background:#fff;border-radius:10px;padding:20px;margin-bottom:20px;box-shadow:0 1px 3px rgba(0,0,0,.1)}
.tool-box h2{font-size:16px;margin-bottom:12px}
.tool-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.tool-row label{font-size:13px;font-weight:600;white-space:nowrap}
.tool-row input{padding:8px 12px;border:1px solid #cbd5e0;border-radius:6px;font-size:14px;width:100px}
.btn{border:none;padding:8px 18px;border-radius:6px;cursor:pointer;font-size:13px;font-weight:600}
.btn-blue{background:#3182ce;color:#fff}.btn-blue:hover{background:#2b6cb0}
.btn-del{background:#e53e3e;color:#fff}.btn-del:hover{background:#c53030}
table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.1)}
th{background:#2d3748;color:#fff;padding:10px 12px;text-align:left;font-size:13px;font-weight:600}
td{padding:10px 12px;border-bottom:1px solid #e2e8f0;font-size:13px}
tr:hover td{background:#f7fafc}
.r{text-align:right}
.badge{padding:3px 8px;border-radius:4px;font-size:11px;font-weight:600;text-transform:uppercase}
.b-issued{background:#bee3f8;color:#2a4365}
.b-cancelled{background:#e2e8f0;color:#4a5568}
.b-paid{background:#c6f6d5;color:#22543d}
.empty{text-align:center;padding:40px;color:#a0aec0}
.hint{font-size:12px;color:#718096;margin-top:6px}
</style>
</head>
<body>
<div class="wrap">
  <h1>Bill Manager — <?= htmlspecialchars($PREFIX) ?> Company</h1>
  <p class="sub">Last bill: <strong><?= $PREFIX . str_pad($maxSeq, 3, '0', STR_PAD_LEFT) ?></strong> &nbsp;|&nbsp; Total bills: <?= $invoices->num_rows ?></p>

  <?= $msg ?>

  <div class="tool-box">
    <h2>Re-sequence Bills</h2>
    <form method="POST" class="tool-row" onsubmit="return confirm('This will renumber ALL bills after the number you entered.\nAre you sure?')">
      <label>Keep bills up to <?= $PREFIX ?></label>
      <input type="number" name="reseq_after" value="127" min="0" max="<?= $maxSeq ?>" required>
      <button type="submit" class="btn btn-blue">Fix Sequence →</button>
    </form>
    <p class="hint">Example: Enter 127 → bills after <?= $PREFIX ?>127 will become <?= $PREFIX ?>128, <?= $PREFIX ?>129, <?= $PREFIX ?>130... in order</p>
  </div>

  <table>
    <tr><th>Bill No</th><th>Seq</th><th>Date</th><th>Customer</th><th class="r">Total</th><th>Status</th><th>Action</th></tr>
    <?php if ($invoices->num_rows === 0): ?>
      <tr><td colspan="7" class="empty">No bills found</td></tr>
    <?php else: while ($i = $invoices->fetch_assoc()): ?>
      <tr>
        <td><strong><?= htmlspecialchars($i['invoice_no']) ?></strong></td>
        <td><?= $i['invoice_no_seq'] ?></td>
        <td><?= date('d M Y', strtotime($i['invoice_date'])) ?></td>
        <td><?= htmlspecialchars($i['cname']) ?></td>
        <td class="r">₹<?= number_format($i['total'], 2) ?></td>
        <td><span class="badge b-<?= $i['status'] ?>"><?= $i['status'] ?></span></td>
        <td>
          <form method="POST" style="display:inline" onsubmit="return confirm('Delete <?= htmlspecialchars($i['invoice_no']) ?>?\nAll later bill numbers will shift down.')">
            <input type="hidden" name="delete_id" value="<?= $i['id'] ?>">
            <button type="submit" class="btn btn-del">Delete</button>
          </form>
        </td>
      </tr>
    <?php endwhile; endif; ?>
  </table>
</div>
</body>
</html>
<?php $db->close(); ?>
