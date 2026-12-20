-- PostgreSQL
-- OAuth refresh tokens. Only the SHA-256 of a token is stored. A token is used once: refreshing revokes it and issues
-- the next one in the same family; presenting a revoked token again revokes the whole family.

CREATE TABLE oauth_refresh_tokens (
    id               uuid NOT NULL DEFAULT gen_random_uuid(),
    access_token_id  uuid NOT NULL,
    revoked          boolean NOT NULL DEFAULT false,
    expires_at       timestamp with time zone,
    CONSTRAINT oauth_refresh_tokens_pkey PRIMARY KEY (id)
);

-- Columns added for the refresh_token grant. Applied by hand to a database that already has the table above; nothing
-- ever wrote to it, so the new columns are nullable and need no backfill.
ALTER TABLE oauth_refresh_tokens
    ALTER COLUMN access_token_id DROP NOT NULL,
    ADD COLUMN IF NOT EXISTS token_hash  character(64),
    ADD COLUMN IF NOT EXISTS family_id   uuid,
    ADD COLUMN IF NOT EXISTS user_id     bigint,
    ADD COLUMN IF NOT EXISTS client_id   uuid,
    ADD COLUMN IF NOT EXISTS scopes      text NOT NULL DEFAULT '[]',
    ADD COLUMN IF NOT EXISTS created_at  timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN IF NOT EXISTS updated_at  timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP;

CREATE UNIQUE INDEX IF NOT EXISTS oauth_refresh_tokens_hash_uq ON oauth_refresh_tokens (token_hash);
CREATE INDEX IF NOT EXISTS oauth_refresh_tokens_family_idx ON oauth_refresh_tokens (family_id);
CREATE INDEX IF NOT EXISTS oauth_refresh_tokens_user_idx ON oauth_refresh_tokens (user_id);
