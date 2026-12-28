CREATE TABLE /*_*/rpl_batch (
  rplb_user INTEGER NOT NULL,
  rplb_root INTEGER NOT NULL,
  rplb_id VARBINARY(32) NOT NULL,
  rplb_plan BLOB NOT NULL,
  rplb_state VARBINARY(16) NOT NULL,
  rplb_next INTEGER NOT NULL,
  rplb_inflight INTEGER NOT NULL,
  rplb_token VARBINARY(32) NOT NULL,
  rplb_updated INTEGER NOT NULL,
  PRIMARY KEY (rplb_user, rplb_root)
) /*$wgDBTableOptions*/;
