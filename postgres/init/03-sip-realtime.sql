-- One row per PBX. Only the worker needs access. The recovery snapshot
-- exists only between commit and confirmation by the registration module.
CREATE TABLE IF NOT EXISTS sip_deployment (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    revision bigint NOT NULL DEFAULT 0,
    ownership jsonb NOT NULL DEFAULT '[]',
    recovery jsonb
);
REVOKE ALL ON sip_deployment FROM PUBLIC;
INSERT INTO sip_deployment (singleton) VALUES (true) ON CONFLICT DO NOTHING;
