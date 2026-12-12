<?php
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
require_role(['super_admin', 'general_manager', 'dairy_manager', 'warehouse_keeper', 'production_operator', 'production_verifier', 'production_manager']);

$productionWarehouse = production_location_warehouse();
$quarantineWarehouse = production_location_warehouse('quarantine');
$stock = db()->prepare("SELECT i.name, i.unit, SUM(b.quantity_on_hand) quantity FROM wh_stock_batches b JOIN wh_stock_items i ON i.id=b.stock_item_id WHERE b.warehouse_id=? AND b.quantity_on_hand>0 GROUP BY i.id ORDER BY i.name");
$stock->execute([$productionWarehouse]);
$stock = $stock->fetchAll();
$pending = (int)db()->query("SELECT COUNT(*) FROM pr_milk_receivings WHERE qc_status='pending'")->fetchColumn();
$batches = (int)db()->query("SELECT COUNT(*) FROM pr_batches WHERE status IN ('draft','verified')")->fetchColumn();
require_once __DIR__ . '/../../includes/header.php';
?>
<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap"><div><h2 class="mt-0">🥛 Production Room</h2><p class="text-muted">Dairy receiving, quality control, batch production and traceable stock.</p></div><div><a class="btn secondary" href="<?= BASE_URL ?>/modules/production/batches.php">Production Batches</a> <a class="btn" href="<?= BASE_URL ?>/modules/production/receiving.php">Receive Milk</a></div></div>
<div class="kpi-row"><div class="kpi"><div class="label">Pending QC</div><div class="value"><?= $pending ?></div></div><div class="kpi"><div class="label">Draft / verified batches</div><div class="value"><?= $batches ?></div></div><div class="kpi"><div class="label">Production warehouse</div><div class="value">#<?= $productionWarehouse ?></div></div><div class="kpi"><div class="label">Quarantine warehouse</div><div class="value">#<?= $quarantineWarehouse ?></div></div></div>
<div class="card"><h3>Production Room Stock</h3><table><thead><tr><th>Item</th><th>On hand</th></tr></thead><tbody><?php foreach ($stock as $s): ?><tr><td><?= h($s['name']) ?></td><td><?= number_format((float)$s['quantity'],2) ?> <?= h($s['unit']) ?></td></tr><?php endforeach; ?><?php if (!$stock): ?><tr><td colspan="2" class="text-muted">No approved Production Room stock yet.</td></tr><?php endif; ?></tbody></table></div>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
