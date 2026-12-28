CREATE TABLE /*_*/rpl_batch_result (
  rplr_batch VARBINARY(32) NOT NULL,
  rplr_index INTEGER NOT NULL,
  rplr_status VARBINARY(16) NOT NULL,
  rplr_result BLOB NOT NULL,
  PRIMARY KEY (rplr_batch, rplr_index)
) /*$wgDBTableOptions*/;
