<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;
use MediaWiki\Title\Title;

final class ApiRefresh extends ApiBase {
	public function execute() {
		$params = $this->extractRequestParams();
		$title = Title::newFromText( $params['title'] );
		if ( !$title || $title->hasFragment() ) {
			$this->dieWithError( 'refreshpagelinks-stale', 'invalidtitle' );
		}
		$status = Refresher::run( $this->getAuthority(), $title, $params['pageid'], $params['revid'] );
		if ( !$status->isOK() ) {
			$this->dieStatus( $status );
		}
		$value = $status->getValue();
		if ( isset( $value['categories'] ) ) {
			foreach ( [ 'added', 'removed' ] as $key ) {
				ApiResult::setArrayType( $value['categories'][$key], 'array' );
				ApiResult::setIndexedTagName( $value['categories'][$key], 'category' );
			}
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $value );
	}
	public function getAllowedParams(): array {
		return [
			'title' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => true ],
			'pageid' => [ self::PARAM_TYPE => 'integer', self::PARAM_REQUIRED => true, self::PARAM_MIN => 1 ],
			'revid' => [ self::PARAM_TYPE => 'integer', self::PARAM_REQUIRED => true, self::PARAM_MIN => 1 ]
		];
	}
	public function needsToken() { return 'csrf'; }
	public function mustBePosted() { return true; }
	public function isWriteMode() { return true; }
}
