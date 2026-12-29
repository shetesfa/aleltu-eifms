-- Dept deep audit Dec 29: prevent duplicate egg rounds; dedupe vet mirror cost.
-- Run once. If duplicate egg rows already exist, resolve them before the ALTER.
ALTER TABLE poultry_egg_collections ADD UNIQUE KEY uq_egg_flock_date_round (flock_id, collection_date, round_no);
UPDATE vet_health_records h
JOIN vet_treatments t ON t.subject_type=h.subject_type AND t.subject_id=h.subject_id
  AND t.record_date=h.record_date AND t.condition_name <=> h.condition_name AND t.treatment <=> h.treatment
SET h.cost = 0 WHERE h.cost = t.treatment_cost AND t.treatment_cost > 0;
