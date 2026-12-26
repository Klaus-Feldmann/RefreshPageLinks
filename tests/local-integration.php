<?php
// Run only with an explicitly opted-in, disposable MediaWiki test database.
if ( !defined( 'MEDIAWIKI' ) || getenv( 'RPL_DISPOSABLE_FIXTURE' ) !== '1' ) {
	throw new RuntimeException( 'Disposable fixture only' );
}
use AEWI\RefreshPageLinks\Refresher;
use AEWI\RefreshPageLinks\Hooks;
use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Context\DerivativeContext;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\DerivativeRequest;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

$services = MediaWikiServices::getInstance();
$db = $services->getConnectionProvider()->getPrimaryDatabase();
if ( $db->getDBname() !== 'uai_refresh_fixture' ) {
	throw new RuntimeException( 'Wrong fixture database' );
}
$lb = $services->getDBLoadBalancerFactory();
$ctx = new DerivativeContext( RequestContext::getMain() );
$admin = User::newFromName( 'Admin' );
$ctx->setUser( $admin );
$ctx->setRequest( new DerivativeRequest( $ctx->getRequest(), [], true ) );
function rplCheck( $condition, $message ) {
	if ( !$condition ) { throw new RuntimeException( $message ); }
	echo "PASS $message\n";
}
$flush = static function () use ( $lb ) {
	$lb->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates();
	$lb->commitPrimaryChanges( __METHOD__ );
};
$api = static function ( array $params ) use ( $ctx ) {
	$requestContext = new DerivativeContext( $ctx );
	$requestContext->setAuthority( $ctx->getAuthority() );
	$requestContext->setRequest( new DerivativeRequest( $ctx->getRequest(), $params, true ) );
	$api = new ApiMain( $requestContext, true, true );
	$api->execute();
	return $api->getResult()->getResultData( null, [ 'Strip' => 'all' ] );
};
$token = $ctx->getRequest()->getSession()->getToken()->toString();
$edit = static function ( $name, $content ) use ( $api, $token, $flush ) {
	$r = $api( [ 'action' => 'edit', 'title' => $name, 'text' => $content, 'token' => $token, 'assert' => 'user' ] );
	rplCheck( $r['edit']['result'] === 'Success', 'edit ' . $name );
	$flush();
};
$prefix = 'RPL-fixture-' . random_int( 100000, 999999 );
$edit( 'Template:' . $prefix, '[[Category:' . $prefix . '-old]]' );
$edit( $prefix, '{{' . $prefix . '}}' );
$edit( 'Help:' . $prefix, '{{' . $prefix . '}}' );
$title = Title::newFromText( $prefix );
$other = Title::newFromText( 'Help:' . $prefix );
$state = Refresher::state( $title );
$otherState = Refresher::state( $other );
$cats = static function ( $id ) use ( $db ) {
	return $db->newSelectQueryBuilder()->select( 'lt_title' )->from( 'categorylinks' )
		->join( 'linktarget', null, 'lt_id=cl_target_id' )->where( [ 'cl_from' => $id ] )
		->caller( __METHOD__ )->fetchFieldValues();
};
$edit( 'Template:' . $prefix, '[[Category:' . $prefix . '-new]]' );
rplCheck( in_array( $prefix . '-old', $cats( $state[0] ), true ), 'stale category persists while jobs wait' );
$anonymous = User::newFromName( '192.0.2.1', false );
rplCheck( !Refresher::run( $anonymous, $title, ...$state )->isOK(), 'anonymous user denied' );
rplCheck( !Refresher::run( $admin, $title, $state[0], $state[1] + 1 )->isOK(), 'wrong revision denied' );
$ordinary = $services->getUserFactory()->newFromName( $prefix . '-user' );
$ordinary->addToDatabase();
$flush();
rplCheck( $ordinary->isRegistered() && !$ordinary->isAllowed( 'refreshpagelinks' ), 'ordinary registered user has no RPL right' );
rplCheck( !Refresher::run( $ordinary, $title, ...$state )->isOK(), 'registered user without explicit right denied' );
rplCheck( !Refresher::run( $admin, $title, $otherState[0], $state[1] )->isOK(), 'wrong page identity denied' );
try {
	$api( [ 'action' => 'refreshpagelinks', 'title' => $prefix, 'pageid' => $state[0],
		'revid' => $state[1], 'token' => 'invalid-token', 'assert' => 'user' ] );
	$rejected = false;
} catch ( ApiUsageException $e ) {
	$rejected = str_contains( $e->getMessage(), 'token' );
}
rplCheck( $rejected, 'native API rejects invalid CSRF token' );
rplCheck( $cats( $state[0] ) === [ $prefix . '-old' ], 'denied operations did not update stored links' );
$report = $api( [ 'action' => 'refreshpagelinks', 'title' => $prefix, 'pageid' => $state[0],
	'revid' => $state[1], 'token' => $token, 'assert' => 'user' ] )['refreshpagelinks'];
echo json_encode( $report, JSON_UNESCAPED_UNICODE ) . "\n";
rplCheck( $report['status'] === 'confirmed', 'matching native completion observed' );
rplCheck( $report['categories']['added'] === [ 'Category:' . $prefix . '-new' ], 'added category report' );
rplCheck( $report['categories']['removed'] === [ 'Category:' . $prefix . '-old' ], 'removed category report' );
rplCheck( Refresher::state( $title ) === $state, 'page ID and revision unchanged' );
rplCheck( $cats( $state[0] ) === [ $prefix . '-new' ], 'categorylinks repaired' );
rplCheck( $cats( $otherState[0] ) === [ $prefix . '-old' ], 'other page not updated recursively' );
$r = Refresher::run( $admin, $other, ...$otherState )->getValue();
rplCheck( $r['status'] === 'confirmed' && $cats( $otherState[0] ) === [ $prefix . '-new' ], 'Help namespace repaired' );
$r = Refresher::run( $admin, $title, ...$state )->getValue();
rplCheck( $r['status'] === 'confirmed' && $r['categories']['addedCount'] === 0 && $r['categories']['removedCount'] === 0, 'idempotent refresh' );
rplCheck( Refresher::diff( null, [] ) === null, 'incomplete snapshot not represented as empty diff' );
// Confirm the skin link, including a site-specific system message, in a real skin context.
$ctx->setTitle( $title );
$ctx->setRequest( new DerivativeRequest( $ctx->getRequest(), [ 'action' => 'view' ], false ) );
$edit( 'MediaWiki:Refreshpagelinks-toolbox', 'RPL diagnostic label' );
$skin = $services->getSkinFactory()->makeSkin( 'vector-2022' );
$skin->setContext( $ctx );
$sidebar = [ 'TOOLBOX' => [] ];
Hooks::onSidebarBeforeOutput( $skin, $sidebar );
rplCheck( isset( $sidebar['TOOLBOX']['refreshpagelinks'] ), 'toolbox link for admin' );
rplCheck( $sidebar['TOOLBOX']['refreshpagelinks']['text'] === 'RPL diagnostic label', 'toolbox label from system message' );
echo "ALL PASS\n";
