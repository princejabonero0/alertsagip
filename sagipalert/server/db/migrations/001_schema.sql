-- =====================================================================
-- SagipAlert schema (PostgreSQL 14+ REQUIRED: audit hash uses numeric epoch)
-- Run as the OWNER role, never as the application role.
-- =====================================================================
BEGIN;

CREATE EXTENSION IF NOT EXISTS pgcrypto;

-- ---------------------------------------------------------------------
-- Accounts
-- ---------------------------------------------------------------------
CREATE TABLE users (
  id             BIGSERIAL PRIMARY KEY,
  role           TEXT NOT NULL CHECK (role IN ('resident','dispatcher','responder','admin')),
  full_name      TEXT NOT NULL CHECK (length(btrim(full_name)) >= 2),
  email          TEXT NOT NULL,
  phone          TEXT,                       -- plaintext; maskable by retention job
  phone_hash     TEXT,                       -- HMAC-SHA256 (keyed by app secret) for matching
  password_hash  TEXT NOT NULL,              -- bcrypt
  language       TEXT NOT NULL DEFAULT 'en' CHECK (language IN ('en','ceb')),
  is_active      BOOLEAN NOT NULL DEFAULT TRUE,
  failed_logins  INT NOT NULL DEFAULT 0,
  locked_until   TIMESTAMPTZ,
  last_login     TIMESTAMPTZ,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX users_email_uq ON users (lower(email));
CREATE INDEX users_role_idx ON users (role) WHERE is_active;

CREATE TABLE refresh_tokens (
  id          BIGSERIAL PRIMARY KEY,
  user_id     BIGINT NOT NULL REFERENCES users(id),
  token_hash  TEXT NOT NULL UNIQUE,          -- sha256 of opaque token
  user_agent  TEXT,
  expires_at  TIMESTAMPTZ NOT NULL,
  revoked_at  TIMESTAMPTZ,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX refresh_tokens_user_idx ON refresh_tokens (user_id);

CREATE TABLE password_resets (
  id          BIGSERIAL PRIMARY KEY,
  user_id     BIGINT NOT NULL REFERENCES users(id),
  token_hash  TEXT NOT NULL UNIQUE,
  expires_at  TIMESTAMPTZ NOT NULL,
  used_at     TIMESTAMPTZ,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Reference data
-- ---------------------------------------------------------------------
CREATE TABLE barangays (
  id          SMALLSERIAL PRIMARY KEY,
  name        TEXT NOT NULL UNIQUE,
  center_lat  DOUBLE PRECISION NOT NULL CHECK (center_lat BETWEEN -90 AND 90),
  center_lng  DOUBLE PRECISION NOT NULL CHECK (center_lng BETWEEN -180 AND 180)
);

CREATE TABLE responder_units (
  id              BIGSERIAL PRIMARY KEY,
  name            TEXT NOT NULL UNIQUE,
  agency          TEXT NOT NULL CHECK (agency IN ('MDRRMO','fire','police','health','barangay','other')),
  barangay_id     SMALLINT REFERENCES barangays(id),
  contact_number  TEXT,
  is_active       BOOLEAN NOT NULL DEFAULT TRUE
);

CREATE TABLE responders (
  id           BIGSERIAL PRIMARY KEY,
  user_id      BIGINT NOT NULL UNIQUE REFERENCES users(id),
  unit_id      BIGINT NOT NULL REFERENCES responder_units(id),
  badge_label  TEXT
);
CREATE INDEX responders_unit_idx ON responders (unit_id);

-- 'busy' is set by the system when an assignment is accepted; responders
-- may only toggle active <-> inactive themselves (enforced in service layer).
CREATE TABLE responder_status (
  responder_id      BIGINT PRIMARY KEY REFERENCES responders(id),
  status            TEXT NOT NULL DEFAULT 'inactive' CHECK (status IN ('active','inactive','busy')),
  last_lat          DOUBLE PRECISION,
  last_lng          DOUBLE PRECISION,
  last_location_at  TIMESTAMPTZ,
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Incidents and reports
-- Incident = the response event (dispatcher-curated).
-- Report   = one person's raw submission. Each report keeps its OWN
--            type/description/location so merging never destroys evidence.
-- ---------------------------------------------------------------------
CREATE SEQUENCE incident_code_seq;

CREATE TABLE incidents (
  id                    BIGSERIAL PRIMARY KEY,
  code                  TEXT NOT NULL UNIQUE DEFAULT
                          ('SA-' || to_char(now() AT TIME ZONE 'Asia/Manila','YYYY') || '-' ||
                           lpad(nextval('incident_code_seq')::text, 6, '0')),
  type                  TEXT NOT NULL CHECK (type IN ('vehicular','fire','medical','disaster','other')),
  description           TEXT,
  status                TEXT NOT NULL DEFAULT 'reported' CHECK (status IN
                          ('reported','needs_info','verified','rejected','dispatched',
                           'accepted','en_route','on_scene','resolved','closed')),
  priority              TEXT CHECK (priority IN ('low','medium','high','critical')),
  severity              TEXT CHECK (severity IN ('minor','moderate','severe')),
  lat                   DOUBLE PRECISION NOT NULL CHECK (lat BETWEEN -90 AND 90),
  lng                   DOUBLE PRECISION NOT NULL CHECK (lng BETWEEN -180 AND 180),
  location_precision    TEXT NOT NULL DEFAULT 'exact' CHECK (location_precision IN ('exact','approximate')),
  address_text          TEXT,
  barangay_id           SMALLINT REFERENCES barangays(id),
  trust                 TEXT NOT NULL DEFAULT 'unverified' CHECK (trust IN ('verified','unverified','flagged')),
  occurred_at           TIMESTAMPTZ,                 -- reporter-CLAIMED time (untrusted)
  created_at            TIMESTAMPTZ NOT NULL DEFAULT now(),  -- server time (trusted)
  verified_at           TIMESTAMPTZ,
  resolved_at           TIMESTAMPTZ,
  closed_at             TIMESTAMPTZ,
  rejection_reason      TEXT,
  outcome_summary       TEXT,
  primary_incident_id   BIGINT REFERENCES incidents(id),  -- set when merged into another incident
  seq                   BIGINT NOT NULL DEFAULT 0,        -- per-incident event counter
  CONSTRAINT rejected_needs_reason CHECK (status <> 'rejected' OR length(btrim(rejection_reason)) >= 3),
  -- Cannot leave triage without classification:
  CONSTRAINT classified_after_triage CHECK (
    status IN ('reported','needs_info','rejected') OR (priority IS NOT NULL AND severity IS NOT NULL)),
  CONSTRAINT no_self_merge CHECK (primary_incident_id IS NULL OR primary_incident_id <> id)
);
CREATE INDEX incidents_queue_idx   ON incidents (status, priority, created_at);
CREATE INDEX incidents_dup_idx     ON incidents (type, created_at);
CREATE INDEX incidents_geo_idx     ON incidents (lat, lng);           -- bounding-box prefilter
CREATE INDEX incidents_barangay_idx ON incidents (barangay_id, created_at);
CREATE INDEX incidents_primary_idx ON incidents (primary_incident_id) WHERE primary_incident_id IS NOT NULL;

CREATE TABLE reports (
  id                   BIGSERIAL PRIMARY KEY,
  incident_id          BIGINT NOT NULL REFERENCES incidents(id),
  client_report_id     UUID UNIQUE,                 -- idempotency key for offline queue retries
  reporter_user_id     BIGINT REFERENCES users(id),
  reporter_name        TEXT,
  reporter_phone       TEXT,                        -- nulled/masked by retention job
  reporter_phone_hash  TEXT NOT NULL,               -- survives masking: duplicate/blacklist/rate checks
  phone_masked_at      TIMESTAMPTZ,
  phone_verified       BOOLEAN NOT NULL DEFAULT FALSE,
  device_id            TEXT,
  submit_ip_hash       TEXT,
  is_panic             BOOLEAN NOT NULL DEFAULT FALSE,
  report_type          TEXT NOT NULL CHECK (report_type IN ('vehicular','fire','medical','disaster','other')),
  description          TEXT,                        -- optional: panic reports add details later
  lat                  DOUBLE PRECISION CHECK (lat BETWEEN -90 AND 90),
  lng                  DOUBLE PRECISION CHECK (lng BETWEEN -180 AND 180),
  location_source      TEXT NOT NULL CHECK (location_source IN ('gps','pin','manual')),
  address_text         TEXT,
  barangay_id          SMALLINT REFERENCES barangays(id),
  occurred_at          TIMESTAMPTZ,
  client_created_at    TIMESTAMPTZ,                 -- when the device queued it (offline)
  submitted_offline    BOOLEAN NOT NULL DEFAULT FALSE,
  photo_path           TEXT,                        -- EXIF-stripped, stored outside web root
  photo_purged_at      TIMESTAMPTZ,
  created_at           TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX reports_incident_idx ON reports (incident_id);
CREATE INDEX reports_phone_idx    ON reports (reporter_phone_hash, created_at);
CREATE INDEX reports_device_idx   ON reports (device_id, created_at);
CREATE INDEX reports_user_idx     ON reports (reporter_user_id, created_at) WHERE reporter_user_id IS NOT NULL;

-- ---------------------------------------------------------------------
-- Phone verification (OTP once per device)
-- ---------------------------------------------------------------------
CREATE TABLE phone_verifications (
  id           BIGSERIAL PRIMARY KEY,
  phone_hash   TEXT NOT NULL,
  device_id    TEXT NOT NULL,
  otp_hash     TEXT NOT NULL,
  attempts     INT NOT NULL DEFAULT 0,
  expires_at   TIMESTAMPTZ NOT NULL,
  verified_at  TIMESTAMPTZ,
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX phone_verifications_lookup ON phone_verifications (phone_hash, device_id, created_at);

CREATE TABLE verified_devices (
  id           BIGSERIAL PRIMARY KEY,
  device_id    TEXT NOT NULL UNIQUE,
  phone_hash   TEXT NOT NULL,
  verified_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  revoked      BOOLEAN NOT NULL DEFAULT FALSE
);
CREATE INDEX verified_devices_phone_idx ON verified_devices (phone_hash);

-- Raw token is never stored, only its sha256. One token per report so each
-- reporter (including linked duplicates) can be revoked individually.
CREATE TABLE tracking_tokens (
  id          BIGSERIAL PRIMARY KEY,
  report_id   BIGINT NOT NULL REFERENCES reports(id),
  token_hash  TEXT NOT NULL UNIQUE,
  expires_at  TIMESTAMPTZ NOT NULL,   -- extended to resolved_at + grace when incident resolves
  revoked     BOOLEAN NOT NULL DEFAULT FALSE,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX tracking_tokens_report_idx ON tracking_tokens (report_id);

-- ---------------------------------------------------------------------
-- Verification, assignment, tracking
-- ---------------------------------------------------------------------
CREATE TABLE contact_attempts (
  id             BIGSERIAL PRIMARY KEY,
  incident_id    BIGINT NOT NULL REFERENCES incidents(id),
  report_id      BIGINT REFERENCES reports(id),
  dispatcher_id  BIGINT NOT NULL REFERENCES users(id),
  method         TEXT NOT NULL CHECK (method IN ('call','sms')),
  outcome        TEXT NOT NULL CHECK (outcome IN ('reached','no_answer','wrong_number','refused','sms_sent')),
  notes          TEXT,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX contact_attempts_incident_idx ON contact_attempts (incident_id, created_at);

-- One incident -> many assignments (e.g. BFP + ambulance).
CREATE TABLE assignments (
  id                    BIGSERIAL PRIMARY KEY,
  incident_id           BIGINT NOT NULL REFERENCES incidents(id),
  responder_id          BIGINT NOT NULL REFERENCES responders(id),
  unit_id               BIGINT NOT NULL REFERENCES responder_units(id),
  assigned_by           BIGINT NOT NULL REFERENCES users(id),
  status                TEXT NOT NULL DEFAULT 'pending' CHECK (status IN
                          ('pending','accepted','en_route','on_scene','completed',
                           'declined','timed_out','cancelled')),
  decline_reason        TEXT,
  suggested_rank        INT,                         -- rank shown to dispatcher (suggestion only)
  suggested_distance_m  INT,
  eta_seconds           INT,
  suggestion_overridden BOOLEAN NOT NULL DEFAULT FALSE,  -- dispatcher chose a non-top-ranked responder
  assigned_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
  timeout_at            TIMESTAMPTZ NOT NULL,        -- scheduler polls this; no in-memory timers
  timeout_alerted_at    TIMESTAMPTZ,                 -- makes the alert idempotent
  responded_at          TIMESTAMPTZ,
  en_route_at           TIMESTAMPTZ,
  on_scene_at           TIMESTAMPTZ,
  completed_at          TIMESTAMPTZ,
  ended_at              TIMESTAMPTZ,
  completion_notes      TEXT,
  CONSTRAINT decline_needs_reason CHECK (status <> 'declined' OR length(btrim(decline_reason)) >= 3)
);
CREATE INDEX assignments_incident_idx ON assignments (incident_id);
CREATE INDEX assignments_timeout_idx  ON assignments (timeout_at) WHERE status = 'pending';
-- DB-level guarantee: a responder holds at most ONE live assignment, so a
-- race between two dispatchers cannot double-book a responder.
CREATE UNIQUE INDEX assignments_one_live_per_responder
  ON assignments (responder_id)
  WHERE status IN ('pending','accepted','en_route','on_scene');

CREATE TABLE location_updates (
  id             BIGSERIAL PRIMARY KEY,
  assignment_id  BIGINT NOT NULL REFERENCES assignments(id),
  lat            DOUBLE PRECISION NOT NULL CHECK (lat BETWEEN -90 AND 90),
  lng            DOUBLE PRECISION NOT NULL CHECK (lng BETWEEN -180 AND 180),
  accuracy_m     REAL,
  heading        REAL,
  speed_mps      REAL,
  recorded_at    TIMESTAMPTZ NOT NULL,     -- device time, clamped by server
  received_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX location_updates_assignment_idx ON location_updates (assignment_id, recorded_at DESC);
CREATE INDEX location_updates_purge_idx      ON location_updates (received_at);

-- ---------------------------------------------------------------------
-- Documentation, linking, alerts, notifications
-- ---------------------------------------------------------------------
CREATE TABLE incident_status_history (
  id           BIGSERIAL PRIMARY KEY,
  incident_id  BIGINT NOT NULL REFERENCES incidents(id),
  from_status  TEXT,
  to_status    TEXT NOT NULL,
  changed_by   BIGINT REFERENCES users(id),   -- NULL = system-derived
  note         TEXT,
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX status_history_incident_idx ON incident_status_history (incident_id, created_at);

CREATE TABLE incident_activities (
  id            BIGSERIAL PRIMARY KEY,
  incident_id   BIGINT NOT NULL REFERENCES incidents(id),
  assignment_id BIGINT REFERENCES assignments(id),
  author_id     BIGINT NOT NULL REFERENCES users(id),
  description   TEXT NOT NULL CHECK (length(btrim(description)) > 0),
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX activities_incident_idx ON incident_activities (incident_id, created_at);

CREATE TABLE incident_links (
  id                  BIGSERIAL PRIMARY KEY,
  incident_id         BIGINT NOT NULL REFERENCES incidents(id),   -- the newer/candidate incident
  linked_incident_id  BIGINT NOT NULL REFERENCES incidents(id),   -- the existing/primary incident
  link_type           TEXT NOT NULL CHECK (link_type IN ('possible_duplicate','merged','related','dismissed')),
  distance_m          INT,
  minutes_apart       INT,
  confirmed_by        BIGINT REFERENCES users(id),
  created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (incident_id, linked_incident_id),
  CHECK (incident_id <> linked_incident_id)
);

CREATE TABLE escalation_alerts (
  id               BIGSERIAL PRIMARY KEY,
  incident_id      BIGINT NOT NULL REFERENCES incidents(id),
  reason           TEXT NOT NULL CHECK (reason IN ('no_accept','declined','timeout','unattended_queue')),
  raised_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  acknowledged_by  BIGINT REFERENCES users(id),
  acknowledged_at  TIMESTAMPTZ
);
-- At most one OPEN alert per incident+reason: the scheduler can re-run safely.
CREATE UNIQUE INDEX escalation_open_uq ON escalation_alerts (incident_id, reason) WHERE acknowledged_at IS NULL;

CREATE TABLE notifications (
  id           BIGSERIAL PRIMARY KEY,
  user_id      BIGINT NOT NULL REFERENCES users(id),
  incident_id  BIGINT REFERENCES incidents(id),
  title        TEXT NOT NULL,
  body         TEXT NOT NULL,
  read_at      TIMESTAMPTZ,
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX notifications_user_idx ON notifications (user_id, read_at, created_at DESC);

-- SMS outbox + delivery log. NOTE: bodies may contain a raw tracking link
-- (a bearer token). The retention job nulls `body` once the row reaches a
-- terminal state, so the hashed-token design is not defeated by this table.
CREATE TABLE sms_logs (
  id            BIGSERIAL PRIMARY KEY,
  report_id     BIGINT REFERENCES reports(id),
  incident_id   BIGINT REFERENCES incidents(id),
  phone_hash    TEXT NOT NULL,
  to_number     TEXT,                    -- needed for sending/retry; nulled with body
  template      TEXT NOT NULL,
  language      TEXT NOT NULL DEFAULT 'en',
  body          TEXT,
  body_purged_at TIMESTAMPTZ,
  provider      TEXT NOT NULL,
  status        TEXT NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','delivered','failed')),
  provider_ref  TEXT,
  error         TEXT,
  attempts      INT NOT NULL DEFAULT 0,
  next_retry_at TIMESTAMPTZ,
  dedup_key     TEXT UNIQUE,             -- e.g. '<incidentId>:<phoneHash>:<template>'
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX sms_logs_retry_idx ON sms_logs (next_retry_at) WHERE status = 'queued';
CREATE INDEX sms_logs_month_idx ON sms_logs (created_at);

CREATE TABLE feedback (
  id           BIGSERIAL PRIMARY KEY,
  incident_id  BIGINT NOT NULL REFERENCES incidents(id),
  report_id    BIGINT NOT NULL UNIQUE REFERENCES reports(id),   -- one rating per reporter
  rating       SMALLINT NOT NULL CHECK (rating BETWEEN 1 AND 5),
  comment      TEXT CHECK (comment IS NULL OR length(comment) <= 1000),
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE blacklisted_numbers (
  id          BIGSERIAL PRIMARY KEY,
  phone_hash  TEXT NOT NULL UNIQUE,
  reason      TEXT NOT NULL,
  added_by    BIGINT NOT NULL REFERENCES users(id),
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at  TIMESTAMPTZ
);

CREATE TABLE retention_settings (
  id           SMALLSERIAL PRIMARY KEY,
  key          TEXT NOT NULL UNIQUE,
  value_int    INT NOT NULL CHECK (value_int >= 0),
  description  TEXT NOT NULL,
  updated_by   BIGINT REFERENCES users(id),
  updated_at   TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---------------------------------------------------------------------
-- Audit log: immutable, hash-chained, enforced INSIDE the database.
-- (Grants are revoked in 002_security.sql; triggers below protect even
--  against accidental UPDATE/DELETE by the owner role.)
-- id/created_at/hashes are assigned in the trigger AFTER taking an
-- advisory lock, so chain order always equals id order under concurrency.
-- No FK on user_id on purpose: an FK action would require UPDATE/DELETE.
-- ---------------------------------------------------------------------
CREATE SEQUENCE audit_logs_id_seq;

CREATE TABLE audit_logs (
  id          BIGINT PRIMARY KEY,
  user_id     BIGINT,
  actor_role  TEXT,
  action      TEXT NOT NULL,
  entity      TEXT,
  entity_id   TEXT,
  ip          TEXT,
  detail      JSONB NOT NULL DEFAULT '{}'::jsonb,
  prev_hash   TEXT NOT NULL,
  row_hash    TEXT NOT NULL,
  created_at  TIMESTAMPTZ NOT NULL
);
CREATE INDEX audit_logs_user_idx   ON audit_logs (user_id, created_at DESC);
CREATE INDEX audit_logs_entity_idx ON audit_logs (entity, entity_id);
CREATE INDEX audit_logs_action_idx ON audit_logs (action, created_at DESC);

CREATE FUNCTION audit_row_hash(a audit_logs) RETURNS TEXT AS $$
  SELECT encode(digest(concat_ws('|',
    a.id, a.prev_hash, COALESCE(a.user_id::text,''), COALESCE(a.actor_role,''),
    a.action, COALESCE(a.entity,''), COALESCE(a.entity_id,''), COALESCE(a.ip,''),
    a.detail::text, extract(epoch FROM a.created_at)::text), 'sha256'), 'hex');
$$ LANGUAGE sql IMMUTABLE;

CREATE FUNCTION audit_logs_before_insert() RETURNS trigger AS $$
DECLARE prev TEXT;
BEGIN
  PERFORM pg_advisory_xact_lock(727001);                  -- serialize chain writers
  SELECT row_hash INTO prev FROM audit_logs ORDER BY id DESC LIMIT 1;
  NEW.id         := nextval('audit_logs_id_seq');
  NEW.created_at := clock_timestamp();
  NEW.prev_hash  := COALESCE(prev, repeat('0', 64));
  NEW.row_hash   := audit_row_hash(NEW);                  -- caller-supplied hashes are overwritten
  RETURN NEW;
END $$ LANGUAGE plpgsql;

CREATE TRIGGER audit_logs_chain BEFORE INSERT ON audit_logs
  FOR EACH ROW EXECUTE FUNCTION audit_logs_before_insert();

CREATE FUNCTION audit_logs_immutable() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION 'audit_logs is append-only (% blocked)', TG_OP USING ERRCODE = '42501';
END $$ LANGUAGE plpgsql;

CREATE TRIGGER audit_logs_no_update BEFORE UPDATE OR DELETE ON audit_logs
  FOR EACH ROW EXECUTE FUNCTION audit_logs_immutable();
CREATE TRIGGER audit_logs_no_truncate BEFORE TRUNCATE ON audit_logs
  FOR EACH STATEMENT EXECUTE FUNCTION audit_logs_immutable();

-- Returns NULL if the chain is intact, otherwise the id of the first bad row.
-- Limit: deleting the NEWEST rows is undetectable from inside the DB; export
-- the latest row_hash off-system (e.g. print it in each monthly report).
CREATE FUNCTION verify_audit_chain() RETURNS BIGINT AS $$
DECLARE r audit_logs; expected TEXT := repeat('0', 64);
BEGIN
  FOR r IN SELECT * FROM audit_logs ORDER BY id LOOP
    IF r.prev_hash <> expected OR r.row_hash <> audit_row_hash(r) THEN
      RETURN r.id;
    END IF;
    expected := r.row_hash;
  END LOOP;
  RETURN NULL;
END $$ LANGUAGE plpgsql STABLE;

COMMIT;
