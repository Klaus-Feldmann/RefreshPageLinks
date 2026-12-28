<?php
declare( strict_types=1 );

namespace AEWI\RefreshPageLinks;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;
use MediaWiki\Title\Title;

final class ApiPlan extends ApiBase {
	public function execute() {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		$p = $this->extractRequestParams();
		$title = Title::newFromText( $p['title'] );
		if ( !$title || $title->getFragment() !== '' || $title->isExternal() ) {
			$this->dieWithError( 'refreshpagelinks-stale', 'invalidtitle' );
		}
		$status = BatchPlan::build( $this->getAuthority(), $title, $p['pageid'], $p['revid'], $p['scope'], $p['allowpartial'], $p['limit'] );
		if ( !$status->isOK() ) {
			$this->dieStatus( $status );
		}
		$value = $status->getValue();
		$value['planhash'] = BatchStore::hashPlan( $value );
		ApiResult::setArrayType( $value['pages'], 'array' );
		ApiResult::setIndexedTagName( $value['pages'], 'page' );
		$this->getResult()->addValue( null, $this->getModuleName(), $value );
	}
	public function getAllowedParams(): array {
		return [
			'title' => [ self::PARAM_TYPE => 'string', self::PARAM_REQUIRED => true ],
			'pageid' => [ self::PARAM_TYPE => 'integer', self::PARAM_REQUIRED => true, self::PARAM_MIN => 1 ],
			'revid' => [ self::PARAM_TYPE => 'integer', self::PARAM_REQUIRED => true, self::PARAM_MIN => 1 ],
			'scope' => [ self::PARAM_TYPE => [ 'subpages', 'category', 'class' ], self::PARAM_REQUIRED => true ],
			'allowpartial' => [ self::PARAM_TYPE => 'boolean', self::PARAM_DFLT => false ],
			'limit' => [ self::PARAM_TYPE => 'integer', self::PARAM_MIN => 100, self::PARAM_MAX => BatchPlan::MAX_PAGES, self::PARAM_DFLT => BatchPlan::DEFAULT_PAGES ]
		];
	}
}
