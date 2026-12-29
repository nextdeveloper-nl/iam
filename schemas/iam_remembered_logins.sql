-- PostgreSQL
-- "Remember me" on the sign-in page. One row per remembered browser. Only the SHA-256 of the cookie's token is kept.
-- security_stamp is a hash of the user's password and authenticator setup when the row was made: once either changes,
-- the row no longer signs anyone in. Applied by hand like the other schemas here.

CREATE TABLE iam_remembered_logins (
    id              bigserial PRIMARY KEY,
    iam_user_id     bigint NOT NULL,
    token_hash      character(64) NOT NULL,
    security_stamp  character(64) NOT NULL,
    user_agent      text,
    expires_at      timestamp with time zone NOT NULL,
    last_used_at    timestamp with time zone,
    created_at      timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT iam_remembered_logins_user_fk FOREIGN KEY (iam_user_id) REFERENCES iam_users (id)
);

CREATE UNIQUE INDEX iam_remembered_logins_token_uq ON iam_remembered_logins (token_hash);
CREATE INDEX iam_remembered_logins_user_idx ON iam_remembered_logins (iam_user_id);
