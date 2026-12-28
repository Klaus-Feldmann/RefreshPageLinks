CREATE TABLE /*_*/rpl_batch (
  rplb_user INT UNSIGNED NOT NULL,
  rplb_root INT UNSIGNED NOT NULL,
  rplb_id VARBINARY(32) NOT NULL,
  rplb_plan MEDIUMBLOB NOT NULL,
  rplb_state VARBINARY(16) NOT NULL,
  rplb_next INT UNSIGNED NOT NULL,
  rplb_inflight INTEGER NOT NULL,
  rplb_token VARBINARY(32) NOT NULL,
  rplb_updated BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (rplb_user, rplb_root)
) /*$wgDBTableOptions*/;
