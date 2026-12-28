<?php
// Run only against a disposable schema prepared by the test command.
define('DB_NAME', 'aleltu_eifms_production_test');
$_SESSION['user'] = ['id' => 1, 'role' => 'production_operator'];
function current_user(): ?array { return $_SESSION['user'] ?? null; }
require_once __DIR__ . '/../includes/functions.php';

function ok(bool $condition, string $message): void { if (!$condition) throw new RuntimeException("FAIL: {$message}"); echo "PASS: {$message}\n"; }
function as_user(int $id, string $role): void { $_SESSION['user'] = ['id' => $id, 'role' => $role]; }

$pdo = db();
$raw = (int)$pdo->query("SELECT id FROM wh_stock_items WHERE sku='MILK-RAW'")->fetchColumn();
$ingredient = (int)$pdo->query("SELECT id FROM wh_stock_items WHERE sku='TEST-CULTURE'")->fetchColumn();
$yogurt = (int)$pdo->query("SELECT id FROM wh_stock_items WHERE sku='TEST-YOGURT'")->fetchColumn();
$cheese = (int)$pdo->query("SELECT id FROM wh_stock_items WHERE sku='TEST-CHEESE'")->fetchColumn();
$prod = production_location_warehouse();

// Farm milk already sits in the Milk Cold Store; QC approval moves it.
stock_receive(1, $raw, 10, 'dairy', null, 'test', 0);
$receiving = production_create_milk_receiving(['source_type'=>'farm_transfer','physical_quantity_liters'=>10,'source_reference'=>'TEST-FARM-1']);
as_user(2, 'production_verifier');
production_approve_milk_receiving($receiving, 10, 0, 0, 'passed');
ok(abs(stock_current($prod, $raw) - 10) < .01, 'approved milk reaches usable Production Room stock once');
try { production_approve_milk_receiving($receiving, 10, 0, 0); throw new RuntimeException('duplicate QC approval was allowed'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'already processed'), 'duplicate QC approval is prevented'); }

as_user(1, 'production_operator');
stock_receive($prod, $ingredient, 1, 'test', null, 'test', 10);
$batch = production_create_batch(['production_started_at'=>date('Y-m-d H:i:s')], [
 ['stock_item_id'=>$raw,'quantity'=>5,'unit'=>'L','input_type'=>'raw_milk'],
 ['stock_item_id'=>$ingredient,'quantity'=>1,'unit'=>'kg','input_type'=>'ingredient'],
], [
 ['stock_item_id'=>$yogurt,'product_type'=>'Yogurt','quantity'=>2,'unit'=>'L','allocation_percent'=>60],
 ['stock_item_id'=>$cheese,'product_type'=>'Cheese','quantity'=>1,'unit'=>'kg','allocation_percent'=>40],
]);
as_user(2, 'production_verifier'); production_verify_batch($batch);
as_user(1, 'production_operator');
try { production_approve_batch($batch); throw new RuntimeException('operator approval was allowed'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'not authorized'), 'operator cannot approve a batch'); }
as_user(3, 'production_manager'); production_approve_batch($batch);
ok(abs(stock_current($prod,$raw)-5)<.01, 'approved batch consumes raw milk once');
ok(abs(stock_current($prod,$ingredient))<.01, 'approved batch consumes ingredient once');
ok(abs(stock_current(1,$yogurt)-2)<.01 && abs(stock_current(1,$cheese)-1)<.01, 'approved batch posts finished outputs to their resolved (milk) store once');
ok($pdo->query("SELECT status FROM pr_batches WHERE id={$batch}")->fetchColumn()==='approved', 'batch locks as approved');
try { production_approve_batch($batch); throw new RuntimeException('duplicate batch approval was allowed'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'verified'), 'duplicate batch posting is prevented'); }

as_user(4, 'dairy_manager');
$pdo->exec("INSERT INTO dairy_milking_sessions (id,session_date,session_type,recorded_by) VALUES (99,CURDATE(),'morning',4)");
$pdo->exec("INSERT INTO dairy_milk_yield_entries (milking_session_id,cow_id,yield_liters,recorded_by) VALUES (99,1,8,4)");
milking_close_and_transfer(99, 1, $raw);
milking_close_and_transfer(99, 1, $raw);
ok((int)$pdo->query("SELECT COUNT(*) FROM dairy_milk_transfers WHERE milking_session_id=99")->fetchColumn()===1, 'farm milk transfer is idempotent');
ok(abs(stock_current(1, $raw)-8)<.01, 'farm milk stock transfer posts once');

as_user(1, 'production_operator');
$bad = production_create_batch([], [['stock_item_id'=>$raw,'quantity'=>1000,'unit'=>'L','input_type'=>'raw_milk']], [['stock_item_id'=>$yogurt,'product_type'=>'Yogurt','quantity'=>1,'unit'=>'L','allocation_percent'=>100]]);
as_user(2, 'production_verifier'); production_verify_batch($bad); as_user(3, 'production_manager');
try { production_approve_batch($bad); throw new RuntimeException('insufficient-stock batch posted'); } catch (RuntimeException $e) { ok(str_contains($e->getMessage(), 'Cannot issue'), 'insufficient stock causes approval failure'); }
ok($pdo->query("SELECT status FROM pr_batches WHERE id={$bad}")->fetchColumn()==='verified', 'failed approval rolls batch status back');
ok(abs(stock_current($prod,$raw)-5)<.01, 'failed approval rolls stock back');
echo "Production Room isolated test complete.\n";
