CREATE TABLE /*_*/rpl_batch (
  rplb_user INTEGER NOT NULL,
  rplb_root INTEGER NOT NULL,
  rplb_id VARCHAR(32) NOT NULL,
  rplb_plan BYTEA NOT NULL,
  rplb_state VARCHAR(16) NOT NULL,
  rplb_next INTEGER NOT NULL,
  rplb_inflight INTEGER NOT NULL,
  rplb_token VARCHAR(32) NOT NULL,
  rplb_updated BIGINT NOT NULL,
  PRIMARY KEY (rplb_user, rplb_root)
);
