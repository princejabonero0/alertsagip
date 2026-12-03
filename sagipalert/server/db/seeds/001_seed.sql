-- =====================================================================
-- SagipAlert DEMO seed. Run as OWNER after migrations. DEV/DEMO ONLY.
--  * All demo accounts share the password:  ChangeMe!2026
--  * Phone numbers are FAKE (0900-000-00xx).
--  * phone_hash values here use plain sha256 so seeded rows are readable;
--    the app uses a KEYED HMAC, so seeded hashes will NOT match live
--    reports. Seeded numbers therefore never trigger live blacklist or
--    duplicate checks. That is intended.
--  * Demo tracking tokens (raw): demo-track-token-0001 / -0002
--    (stored only as sha256, exactly like production tokens).
--  * Barangay coordinates are APPROXIMATE placeholders; replace with
--    PSA/PhilGIS centroids before any pilot.
-- =====================================================================
BEGIN;

-- ---------------- Barangays ----------------
-- NOTE: 18 are listed. Minglanilla is commonly cited as having 19.
-- Verify against the PSA list and add the missing one; do not trust this seed.
INSERT INTO barangays (name, center_lat, center_lng) VALUES
 ('Cadulawan',        10.2290, 123.7700),
 ('Calajoan',         10.2410, 123.7770),
 ('Camp 7',           10.2490, 123.7860),
 ('Cansojong',        10.2522, 123.7800),
 ('Guindaruhan',      10.2600, 123.7720),
 ('Linao',            10.2318, 123.7889),
 ('Lipata',           10.2350, 123.8100),
 ('Manduang',         10.2660, 123.7900),
 ('Pakigne',          10.2380, 123.8010),
 ('Poblacion Ward I', 10.2452, 123.7962),
 ('Poblacion Ward II',10.2460, 123.7975),
 ('Poblacion Ward III',10.2445,123.7985),
 ('Poblacion Ward IV',10.2438, 123.7950),
 ('Tubod',            10.2428, 123.7952),
 ('Tulay',            10.2400, 123.7920),
 ('Tunghaan',         10.2550, 123.7950),
 ('Tungkop',          10.2580, 123.8000),
 ('Vito',             10.2250, 123.8060);

-- ---------------- Retention / tunables ----------------
INSERT INTO retention_settings (key, value_int, description) VALUES
 ('phone_mask_days',        90,  'Days after report creation before reporter phone numbers are masked'),
 ('location_purge_days',    30,  'Days to keep responder location history'),
 ('photo_purge_days',       180, 'Days to keep incident photos'),
 ('sms_body_purge_days',    7,   'Days to keep SMS bodies (contain tracking links) after terminal status'),
 ('assign_timeout_sec',     120, 'Seconds a responder has to accept/decline before dispatcher is alerted'),
 ('escalation_minutes',     3,   'Minutes a Critical/High incident may wait for an accepted responder'),
 ('unattended_queue_min',   2,   'Minutes an unverified report may wait with no dispatcher online before alert'),
 ('dup_radius_m',           150, 'Duplicate detection radius in meters'),
 ('dup_window_min',         30,  'Duplicate detection time window in minutes'),
 ('otp_ttl_sec',            300, 'OTP validity in seconds'),
 ('otp_max_attempts',       5,   'Max OTP guesses per code'),
 ('rate_reports_per_phone_hour', 3, 'Max reports per phone per hour'),
 ('rate_reports_per_device_hour',5, 'Max reports per device per hour'),
 ('rate_reports_per_ip_hour',    20,'Max reports per IP per hour (weak signal: shared carrier IPs)'),
 ('tracking_grace_min',     60,  'Minutes tracking link stays valid after Resolved'),
 ('sms_monthly_cap',        5000,'Hard monthly SMS cap; further messages are logged as failed(cap)'),
 ('location_ping_min_sec',  3,   'Server drops responder pings arriving faster than this');

-- ---------------- Responder units (names are samples; confirm real units with MDRRMO) ----------------
INSERT INTO responder_units (name, agency, barangay_id, contact_number) VALUES
 ('MDRRMO Minglanilla Rescue',            'MDRRMO',   NULL, '09000000101'),
 ('BFP Minglanilla Fire Station',         'fire',     NULL, '09000000102'),
 ('Minglanilla Municipal Police Station', 'police',   NULL, '09000000103'),
 ('Municipal Health Office Ambulance',    'health',   NULL, '09000000104'),
 ('Barangay Tubod Emergency Team',        'barangay', (SELECT id FROM barangays WHERE name='Tubod'), '09000000105'),
 ('Barangay Linao Emergency Team',        'barangay', (SELECT id FROM barangays WHERE name='Linao'), '09000000106');

-- ---------------- Users (pgcrypto bcrypt; compatible with node bcrypt/bcryptjs) ----------------
INSERT INTO users (role, full_name, email, phone, phone_hash, password_hash, language)
SELECT v.role, v.full_name, v.email, v.phone,
       encode(digest('seed:' || v.phone, 'sha256'), 'hex'),
       crypt('ChangeMe!2026', gen_salt('bf', 10)), v.lang
FROM (VALUES
 ('admin',      'System Administrator',  'admin@sagipalert.test',         '09000000001', 'en'),
 ('dispatcher', 'Dispatcher Reyes',      'dispatcher1@sagipalert.test',   '09000000002', 'en'),
 ('dispatcher', 'Dispatcher Cabahug',    'dispatcher2@sagipalert.test',   '09000000003', 'ceb'),
 ('resident',   'Maria Santos',          'resident1@sagipalert.test',     '09000000011', 'ceb'),
 ('resident',   'Juan Dela Cruz',        'resident2@sagipalert.test',     '09000000012', 'en'),
 ('responder',  'Rico Alcantara',        'resp.mdrrmo1@sagipalert.test',  '09000000021', 'en'),
 ('responder',  'Liza Pacaña',           'resp.mdrrmo2@sagipalert.test',  '09000000022', 'ceb'),
 ('responder',  'Dante Villaflor',       'resp.bfp1@sagipalert.test',     '09000000023', 'en'),
 ('responder',  'Officer Ramos',         'resp.pnp1@sagipalert.test',     '09000000024', 'en'),
 ('responder',  'Nurse Abella',          'resp.health1@sagipalert.test',  '09000000025', 'ceb'),
 ('responder',  'Paramedic Lumapas',     'resp.health2@sagipalert.test',  '09000000026', 'en'),
 ('responder',  'Kagawad Tumulak',       'resp.tubod1@sagipalert.test',   '09000000027', 'ceb'),
 ('responder',  'Kagawad Ouano',         'resp.linao1@sagipalert.test',   '09000000028', 'ceb')
) AS v(role, full_name, email, phone, lang);

INSERT INTO responders (user_id, unit_id, badge_label)
SELECT u.id, ru.id, v.badge
FROM (VALUES
 ('resp.mdrrmo1@sagipalert.test','MDRRMO Minglanilla Rescue','MDRRMO-01'),
 ('resp.mdrrmo2@sagipalert.test','MDRRMO Minglanilla Rescue','MDRRMO-02'),
 ('resp.bfp1@sagipalert.test',   'BFP Minglanilla Fire Station','BFP-01'),
 ('resp.pnp1@sagipalert.test',   'Minglanilla Municipal Police Station','PNP-01'),
 ('resp.health1@sagipalert.test','Municipal Health Office Ambulance','AMB-01'),
 ('resp.health2@sagipalert.test','Municipal Health Office Ambulance','AMB-02'),
 ('resp.tubod1@sagipalert.test', 'Barangay Tubod Emergency Team','BTUB-01'),
 ('resp.linao1@sagipalert.test', 'Barangay Linao Emergency Team','BLIN-01')
) AS v(email, unit, badge)
JOIN users u ON u.email = v.email
JOIN responder_units ru ON ru.name = v.unit;

-- Availability: most active, MDRRMO-02 inactive, BFP-01 busy (set again below with a live assignment)
INSERT INTO responder_status (responder_id, status, last_lat, last_lng, last_location_at)
SELECT r.id,
       CASE u.email WHEN 'resp.mdrrmo2@sagipalert.test' THEN 'inactive'
                    WHEN 'resp.bfp1@sagipalert.test'    THEN 'busy'
                    ELSE 'active' END,
       10.2440 + (r.id * 0.0011), 123.7940 + (r.id * 0.0017), now() - interval '20 seconds'
FROM responders r JOIN users u ON u.id = r.user_id;

-- ---------------- Sample incidents, reports, assignments ----------------
DO $$
DECLARE
  d1 BIGINT; res1 BIGINT;
  r_bfp BIGINT; r_amb1 BIGINT; r_mdrrmo1 BIGINT; r_pnp BIGINT;
  u_bfp BIGINT; u_amb BIGINT; u_mdrrmo BIGINT; u_pnp BIGINT;
  iA BIGINT; iB BIGINT; iC BIGINT; inc_d BIGINT; iE BIGINT; inc_f BIGINT; iG BIGINT;
  repA BIGINT; repB BIGINT; repC BIGINT; repD BIGINT; repE BIGINT; repF BIGINT; repG BIGINT;
  asgA BIGINT; asgE BIGINT;
BEGIN
  SELECT id INTO d1  FROM users WHERE email = 'dispatcher1@sagipalert.test';
  SELECT id INTO res1 FROM users WHERE email = 'resident1@sagipalert.test';

  SELECT r.id, r.unit_id INTO r_bfp,    u_bfp    FROM responders r JOIN users u ON u.id=r.user_id WHERE u.email='resp.bfp1@sagipalert.test';
  SELECT r.id, r.unit_id INTO r_amb1,   u_amb    FROM responders r JOIN users u ON u.id=r.user_id WHERE u.email='resp.health1@sagipalert.test';
  SELECT r.id, r.unit_id INTO r_mdrrmo1,u_mdrrmo FROM responders r JOIN users u ON u.id=r.user_id WHERE u.email='resp.mdrrmo1@sagipalert.test';
  SELECT r.id, r.unit_id INTO r_pnp,    u_pnp    FROM responders r JOIN users u ON u.id=r.user_id WHERE u.email='resp.pnp1@sagipalert.test';

  -- A: Fire in Tubod, Critical, BFP on scene (live tracking sample)
  INSERT INTO incidents (type, description, status, priority, severity, lat, lng, address_text, barangay_id, trust, occurred_at, created_at, verified_at)
  VALUES ('fire','House fire, flames visible from the second floor','on_scene','critical','severe',10.2428,123.7952,'Near Tubod public market',
          (SELECT id FROM barangays WHERE name='Tubod'),'verified', now()-interval '14 min', now()-interval '13 min', now()-interval '12 min') RETURNING id INTO iA;
  INSERT INTO reports (incident_id, reporter_user_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, address_text, barangay_id, occurred_at, created_at)
  VALUES (iA, res1, 'Maria Santos','09000000011', encode(digest('seed:09000000011','sha256'),'hex'), TRUE,'dev-seed-001','fire',
          'House fire, flames visible from the second floor',10.2428,123.7952,'gps','Near Tubod public market',(SELECT id FROM barangays WHERE name='Tubod'), now()-interval '14 min', now()-interval '13 min') RETURNING id INTO repA;
  INSERT INTO assignments (incident_id, responder_id, unit_id, assigned_by, status, suggested_rank, suggested_distance_m, eta_seconds, assigned_at, timeout_at, responded_at, en_route_at, on_scene_at)
  VALUES (iA, r_bfp, u_bfp, d1, 'on_scene', 1, 1800, 240, now()-interval '11 min', now()-interval '9 min', now()-interval '10 min', now()-interval '9 min', now()-interval '5 min') RETURNING id INTO asgA;
  INSERT INTO location_updates (assignment_id, lat, lng, accuracy_m, heading, speed_mps, recorded_at) VALUES
    (asgA,10.2460,123.7990,8,200,9.5, now()-interval '8 min'),
    (asgA,10.2441,123.7968,7,205,8.1, now()-interval '6 min'),
    (asgA,10.2429,123.7953,6,0,0.4,   now()-interval '5 min');
  INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note, created_at) VALUES
    (iA,NULL,'reported',NULL,'Report received', now()-interval '13 min'),
    (iA,'reported','verified',d1,'Caller confirmed by phone', now()-interval '12 min'),
    (iA,'verified','dispatched',NULL,'Assignment offered', now()-interval '11 min'),
    (iA,'dispatched','accepted',NULL,'Responder accepted', now()-interval '10 min'),
    (iA,'accepted','en_route',NULL,'Responder en route', now()-interval '9 min'),
    (iA,'en_route','on_scene',NULL,'Responder on scene', now()-interval '5 min');
  INSERT INTO contact_attempts (incident_id, report_id, dispatcher_id, method, outcome, notes, created_at)
    VALUES (iA, repA, d1, 'call','reached','Confirmed fire, no one trapped', now()-interval '12 min');
  INSERT INTO tracking_tokens (report_id, token_hash, expires_at)
    VALUES (repA, encode(digest('demo-track-token-0001','sha256'),'hex'), now()+interval '1 day');
  UPDATE responder_status SET status='busy', updated_at=now() WHERE responder_id = r_bfp;

  -- B: Medical in Linao, High, offer PENDING to AMB-01 (accept/decline demo)
  INSERT INTO incidents (type, description, status, priority, severity, lat, lng, address_text, barangay_id, trust, created_at, verified_at)
  VALUES ('medical','Elderly man collapsed, conscious but chest pain','dispatched','high','severe',10.2318,123.7889,'Linao covered court',
          (SELECT id FROM barangays WHERE name='Linao'),'verified', now()-interval '3 min', now()-interval '2 min') RETURNING id INTO iB;
  INSERT INTO reports (incident_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, created_at)
  VALUES (iB,'Juan Dela Cruz','09000000012', encode(digest('seed:09000000012','sha256'),'hex'), TRUE,'dev-seed-002','medical',
          'Elderly man collapsed, conscious but chest pain',10.2318,123.7889,'pin',(SELECT id FROM barangays WHERE name='Linao'), now()-interval '3 min') RETURNING id INTO repB;
  INSERT INTO assignments (incident_id, responder_id, unit_id, assigned_by, status, suggested_rank, suggested_distance_m, eta_seconds, assigned_at, timeout_at)
  VALUES (iB, r_amb1, u_amb, d1, 'pending', 1, 2400, 420, now()-interval '30 seconds', now()+interval '90 seconds');
  INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note, created_at) VALUES
    (iB,NULL,'reported',NULL,'Report received', now()-interval '3 min'),
    (iB,'reported','verified',d1,'Verified by phone', now()-interval '2 min'),
    (iB,'verified','dispatched',NULL,'Assignment offered', now()-interval '30 seconds');
  INSERT INTO contact_attempts (incident_id, report_id, dispatcher_id, method, outcome, notes, created_at)
    VALUES (iB, repB, d1, 'call','reached','Patient breathing, chest pain', now()-interval '2 min');
  INSERT INTO tracking_tokens (report_id, token_hash, expires_at)
    VALUES (repB, encode(digest('demo-track-token-0002','sha256'),'hex'), now()+interval '1 day');
  INSERT INTO notifications (user_id, incident_id, title, body)
    SELECT u.id, iB, 'New assignment', 'Medical emergency, Linao. Accept or decline.' FROM users u WHERE u.email='resp.health1@sagipalert.test';

  -- C + D: possible duplicate pair (vehicular, Cansojong), both unverified, C submitted offline
  INSERT INTO incidents (type, description, status, lat, lng, address_text, barangay_id, trust, created_at)
  VALUES ('vehicular','Motorcycle and van collision','reported',10.2522,123.7800,'Cansojong highway',
          (SELECT id FROM barangays WHERE name='Cansojong'),'unverified', now()-interval '5 min') RETURNING id INTO iC;
  INSERT INTO reports (incident_id, client_report_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, submitted_offline, client_created_at, created_at)
  VALUES (iC, gen_random_uuid(), 'Anonymous Caller','09000000031', encode(digest('seed:09000000031','sha256'),'hex'), FALSE,'dev-seed-003','vehicular',
          'Motorcycle and van collision',10.2522,123.7800,'gps',(SELECT id FROM barangays WHERE name='Cansojong'), TRUE, now()-interval '9 min', now()-interval '5 min') RETURNING id INTO repC;
  INSERT INTO incidents (type, description, status, lat, lng, address_text, barangay_id, trust, created_at)
  VALUES ('vehicular','Crash on the highway, rider on the ground','reported',10.2524,123.7802,'Cansojong highway',
          (SELECT id FROM barangays WHERE name='Cansojong'),'verified', now()-interval '2 min') RETURNING id INTO inc_d;
  INSERT INTO reports (incident_id, client_report_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, created_at)
  VALUES (inc_d, gen_random_uuid(), 'Pedro Gonzales','09000000032', encode(digest('seed:09000000032','sha256'),'hex'), TRUE,'dev-seed-004','vehicular',
          'Crash on the highway, rider on the ground',10.2524,123.7802,'gps',(SELECT id FROM barangays WHERE name='Cansojong'), now()-interval '2 min') RETURNING id INTO repD;
  INSERT INTO incident_links (incident_id, linked_incident_id, link_type, distance_m, minutes_apart, created_at)
    VALUES (inc_d, iC, 'possible_duplicate', 28, 3, now()-interval '2 min');
  INSERT INTO incident_status_history (incident_id, from_status, to_status, note, created_at) VALUES
    (iC,NULL,'reported','Report received (queued offline, synced)', now()-interval '5 min'),
    (inc_d,NULL,'reported','Report received', now()-interval '2 min');

  -- E: RESOLVED incident with feedback (analytics / response-time sample)
  INSERT INTO incidents (type, description, status, priority, severity, lat, lng, address_text, barangay_id, trust, created_at, verified_at, resolved_at, outcome_summary)
  VALUES ('other','Fallen tree blocking the road','resolved','medium','minor',10.2410,123.7770,'Calajoan main road',
          (SELECT id FROM barangays WHERE name='Calajoan'),'verified', now()-interval '2 hours', now()-interval '1 hour 55 minutes', now()-interval '1 hour 10 minutes',
          'Tree cleared by MDRRMO; road reopened') RETURNING id INTO iE;
  INSERT INTO reports (incident_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, created_at)
  VALUES (iE,'Ana Rivera','09000000033', encode(digest('seed:09000000033','sha256'),'hex'), TRUE,'dev-seed-005','other',
          'Fallen tree blocking the road',10.2410,123.7770,'gps',(SELECT id FROM barangays WHERE name='Calajoan'), now()-interval '2 hours') RETURNING id INTO repE;
  INSERT INTO assignments (incident_id, responder_id, unit_id, assigned_by, status, suggested_rank, suggested_distance_m, eta_seconds, assigned_at, timeout_at, responded_at, en_route_at, on_scene_at, completed_at, ended_at, completion_notes)
  VALUES (iE, r_mdrrmo1, u_mdrrmo, d1, 'completed', 1, 3100, 540, now()-interval '1 hour 50 minutes', now()-interval '1 hour 48 minutes',
          now()-interval '1 hour 49 minutes', now()-interval '1 hour 48 minutes', now()-interval '1 hour 38 minutes', now()-interval '1 hour 12 minutes', now()-interval '1 hour 12 minutes',
          'Tree cut and removed') RETURNING id INTO asgE;
  INSERT INTO incident_activities (incident_id, assignment_id, author_id, description, created_at)
    SELECT iE, asgE, u.id, 'Arrived, cordoned the lane, cut the trunk with chainsaw', now()-interval '1 hour 30 minutes' FROM users u WHERE u.email='resp.mdrrmo1@sagipalert.test';
  INSERT INTO feedback (incident_id, report_id, rating, comment) VALUES (iE, repE, 4, 'Mabilis ang tabang, salamat.');
  INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note, created_at) VALUES
    (iE,NULL,'reported',NULL,'Report received', now()-interval '2 hours'),
    (iE,'reported','verified',d1,'Confirmed by phone', now()-interval '1 hour 55 minutes'),
    (iE,'verified','dispatched',NULL,'Assignment offered', now()-interval '1 hour 50 minutes'),
    (iE,'dispatched','accepted',NULL,'Accepted', now()-interval '1 hour 49 minutes'),
    (iE,'accepted','en_route',NULL,'En route', now()-interval '1 hour 48 minutes'),
    (iE,'en_route','on_scene',NULL,'On scene', now()-interval '1 hour 38 minutes'),
    (iE,'on_scene','resolved',d1,'Road cleared', now()-interval '1 hour 10 minutes');

  -- F: REJECTED report
  INSERT INTO incidents (type, description, status, lat, lng, barangay_id, trust, created_at, rejection_reason)
  VALUES ('medical','Someone is hurt','rejected',10.2380,123.8010,(SELECT id FROM barangays WHERE name='Pakigne'),'unverified', now()-interval '1 day', 'Caller admitted it was a prank') RETURNING id INTO inc_f;
  INSERT INTO reports (incident_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, created_at)
  VALUES (inc_f,'Unknown','09000000034', encode(digest('seed:09000000034','sha256'),'hex'), FALSE,'dev-seed-006','medical','Someone is hurt',10.2380,123.8010,'pin',(SELECT id FROM barangays WHERE name='Pakigne'), now()-interval '1 day') RETURNING id INTO repF;
  INSERT INTO contact_attempts (incident_id, report_id, dispatcher_id, method, outcome, notes, created_at)
    VALUES (inc_f, repF, d1, 'call','refused','Caller said it was a joke', now()-interval '23 hours 50 minutes');
  INSERT INTO blacklisted_numbers (phone_hash, reason, added_by)
    VALUES (encode(digest('seed:09000000034','sha256'),'hex'), 'Prank report (INC rejected)', d1);

  -- G: VERIFIED, High, police DECLINED -> open escalation alert (decline/reassign demo)
  INSERT INTO incidents (type, description, status, priority, severity, lat, lng, address_text, barangay_id, trust, created_at, verified_at)
  VALUES ('disaster','Landslide partly blocking the road, one house threatened','verified','high','moderate',10.2250,123.8060,'Vito upper road',
          (SELECT id FROM barangays WHERE name='Vito'),'verified', now()-interval '8 min', now()-interval '7 min') RETURNING id INTO iG;
  INSERT INTO reports (incident_id, reporter_name, reporter_phone, reporter_phone_hash, phone_verified, device_id, report_type, description, lat, lng, location_source, barangay_id, created_at)
  VALUES (iG,'Rosa Dizon','09000000035', encode(digest('seed:09000000035','sha256'),'hex'), TRUE,'dev-seed-007','disaster',
          'Landslide partly blocking the road, one house threatened',10.2250,123.8060,'gps',(SELECT id FROM barangays WHERE name='Vito'), now()-interval '8 min') RETURNING id INTO repG;
  INSERT INTO assignments (incident_id, responder_id, unit_id, assigned_by, status, decline_reason, suggested_rank, suggested_distance_m, eta_seconds, suggestion_overridden, assigned_at, timeout_at, responded_at, ended_at)
  VALUES (iG, r_pnp, u_pnp, d1, 'declined', 'Currently handling another emergency', 2, 5200, 780, TRUE, now()-interval '5 min', now()-interval '3 min', now()-interval '4 min', now()-interval '4 min');
  INSERT INTO escalation_alerts (incident_id, reason, raised_at) VALUES (iG, 'declined', now()-interval '4 min');
  INSERT INTO incident_status_history (incident_id, from_status, to_status, changed_by, note, created_at) VALUES
    (iG,NULL,'reported',NULL,'Report received', now()-interval '8 min'),
    (iG,'reported','verified',d1,'Verified', now()-interval '7 min'),
    (iG,'verified','dispatched',NULL,'Assignment offered', now()-interval '5 min'),
    (iG,'dispatched','verified',NULL,'Declined by responder; returned to dispatcher', now()-interval '4 min');

  -- SMS log samples (delivery-status demo)
  INSERT INTO sms_logs (report_id, incident_id, phone_hash, template, language, body, provider, status, provider_ref, attempts, dedup_key)
  VALUES
   (repA, iA, encode(digest('seed:09000000011','sha256'),'hex'),'report_received','ceb','[seed] SagipAlert: nadawat ang imong report.', 'mock','delivered','mock-0001',1, iA||':seed-a:report_received'),
   (repE, iE, encode(digest('seed:09000000033','sha256'),'hex'),'resolved','en','[seed] SagipAlert: incident resolved.','mock','failed',NULL,3, iE||':seed-e:resolved');
  UPDATE sms_logs SET error = 'mock provider: simulated failure' WHERE status = 'failed';

  -- Bump seq so clients see non-zero event counters
  UPDATE incidents SET seq = 5 WHERE id IN (iA, iE);
END $$;

-- Tamper-evident marker so the chain starts non-empty
INSERT INTO audit_logs (user_id, actor_role, action, entity, entity_id, detail)
VALUES (NULL, 'system', 'seed.run', 'system', NULL, '{"note":"demo seed loaded"}'::jsonb);

COMMIT;
