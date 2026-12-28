CREATE TABLE /*_*/rpl_batch_result (
  rplr_batch VARCHAR(32) NOT NULL,
  rplr_index INTEGER NOT NULL,
  rplr_status VARCHAR(16) NOT NULL,
  rplr_result BYTEA NOT NULL,
  PRIMARY KEY (rplr_batch, rplr_index)
);
