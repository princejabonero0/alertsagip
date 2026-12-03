-- =====================================================================
-- Least-privilege application role. Run as OWNER after 001_schema.sql.
-- The role is created NOLOGIN here so no password lives in git.
-- Enable it once, manually:
--   ALTER ROLE sagip_app LOGIN PASSWORD '<strong-random-password>';
-- Then point DATABASE_URL at sagip_app. Migrations/seeds keep using the owner.
-- =====================================================================
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sagip_app') THEN
    CREATE ROLE sagip_app NOLOGIN;
  END IF;
END $$;

GRANT USAGE ON SCHEMA public TO sagip_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO sagip_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO sagip_app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public TO sagip_app;

-- Audit log: the app may only INSERT and SELECT.
REVOKE UPDATE, DELETE, TRUNCATE ON audit_logs FROM sagip_app;

-- Tables whose rows must never be hard-deleted by the app
-- (history is deactivated/status-changed, not removed). The only
-- app-level deletes allowed: location_updates (purge), expired tokens.
REVOKE DELETE, TRUNCATE ON
  users, incidents, reports, assignments, incident_status_history,
  incident_activities, incident_links, escalation_alerts, feedback,
  contact_attempts, sms_logs, responder_units, responders
FROM sagip_app;

-- Future tables inherit nothing silently: re-run grants after adding tables.
