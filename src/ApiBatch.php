<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;

final class ApiBatch extends ApiBase {
	public function execute() {
		$p = $this->extractRequestParams();
		$s = new BatchStore( $this->getAuthority() );
		try {
			$value = match ( $p['operation'] ) {
				'status' => $s->status( $p['pageid'] ),
				'create' => $s->create( $p['pageid'], $p['revid'], $p['scope'], $p['allowpartial'], $p['planhash'], $p['limit'] ),
				'run' => $s->run( $p['pageid'], $p['batchid'], $p['expectednext'] ),
				'pause', 'resume', 'close' => $s->control( $p['pageid'], $p['batchid'], $p['operation'] ),
				'report' => $s->report( $p['pageid'], $p['batchid'], $p['offset'] ),
			};
		} catch ( BatchError $e ) {
			$this->dieWithError( $e->getMessage(), $e->getMessage() );
		}
		if ( isset( $value['items'] ) ) {
			foreach ( $value['items'] as &$item ) {
				if ( isset( $item['result']['categories'] ) ) {
					foreach ( [ 'added', 'removed' ] as $key ) {
						ApiResult::setArrayType( $item['result']['categories'][$key], 'array' );
						ApiResult::setIndexedTagName( $item['result']['categories'][$key], 'category' );
					}
				}
			}
			unset( $item );
			ApiResult::setArrayType( $value['items'], 'array' );
			ApiResult::setIndexedTagName( $value['items'], 'item' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $value );
	}
	public function getAllowedParams(): array {
		return [
			'operation' => [ self::PARAM_TYPE => [ 'status', 'create', 'run', 'pause', 'resume', 'close', 'report' ], self::PARAM_REQUIRED => true ],
			'pageid' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 1, self::PARAM_REQUIRED => true ],
			'revid' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 0, self::PARAM_DFLT => 0 ],
			'scope' => [ self::PARAM_TYPE => [ 'subpages', 'category', 'class' ], self::PARAM_DFLT => 'category' ],
			'allowpartial' => [ self::PARAM_TYPE => 'boolean', self::PARAM_DFLT => false ],
			'limit' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 100, self::PARAM_MAX => BatchPlan::MAX_PAGES, self::PARAM_DFLT => BatchPlan::DEFAULT_PAGES ],
			'planhash' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'batchid' => [ self::PARAM_TYPE => 'string', self::PARAM_DFLT => '' ],
			'expectednext' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 0, self::PARAM_MAX => BatchPlan::MAX_PAGES, self::PARAM_DFLT => 0 ],
			'offset' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 0, self::PARAM_MAX => BatchPlan::MAX_PAGES, self::PARAM_DFLT => 0 ],
		];
	}
	public function needsToken() { return 'csrf'; }
	public function mustBePosted() { return true; }
	public function isWriteMode() { return true; }
}
