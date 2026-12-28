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

$prefix = getenv( 'RPL_BATCH_PREFIX' );
if ( !$prefix || !preg_match( '/^RPL-batch-[0-9]+$/D', $prefix ) ) {
	throw new RuntimeException( 'Set a unique RPL_BATCH_PREFIX' );
}
$stage = getenv( 'RPL_BATCH_STAGE' );
$first = Title::newFromText( "Category:$prefix-A" );
$second = Title::newFromText( "Category:$prefix-B" );
$other = Title::newFromText( "$prefix-article" );
$root = Title::newFromText( "Category:$prefix-root" );
$cats = static function ( $id ) use ( $db ) {
	return $db->newSelectQueryBuilder()->select( 'lt_title' )->from( 'categorylinks' )
		->join( 'linktarget', null, 'lt_id=cl_target_id' )->where( [ 'cl_from' => $id ] )
		->caller( __METHOD__ )->fetchFieldValues();
};
if ( $stage === 'setup' ) {
	$edit( "Template:$prefix", "[[Category:$prefix-old]]" );
	$edit( $first->getPrefixedText(), "{{" . $prefix . "}} [[Category:$prefix-root]] [[Category:$prefix-B]]" );
	$edit( $second->getPrefixedText(), "{{" . $prefix . "}} [[Category:$prefix-A]] [[Category:$prefix-root]]" );
	$edit( $other->getPrefixedText(), "{{" . $prefix . "}} [[Category:$prefix-A]] [[Category:$prefix-root]]" );
	$edit( "Template:$prefix", "[[Category:$prefix-new]]" );
	foreach ( [ $first, $second, $other ] as $title ) {
		$state = Refresher::state( $title );
		rplCheck( in_array( "$prefix-old", $cats( $state[0] ), true ), 'stale membership: ' . $title->getPrefixedText() );
		echo 'STATE ' . $title->getPrefixedText() . ' ' . implode( ' ', $state ) . "\n";
	}
} elseif ( $stage === 'verify' || $stage === 'dry' ) {
	foreach ( [ $first, $second, $other ] as $title ) {
		$state = Refresher::state( $title );
		$wanted = $stage === 'verify' && $title->getNamespace() === NS_CATEGORY ? "$prefix-new" : "$prefix-old";
		$unwanted = $stage === 'verify' && $title->getNamespace() === NS_CATEGORY ? "$prefix-old" : "$prefix-new";
		rplCheck( in_array( $wanted, $cats( $state[0] ), true ) &&
			!in_array( $unwanted, $cats( $state[0] ), true ), 'namespace isolation: ' . $title->getPrefixedText() );
		echo 'STATE ' . $title->getPrefixedText() . ' ' . implode( ' ', $state ) . "\n";
	}
} else {
	throw new RuntimeException( 'Set RPL_BATCH_STAGE=setup, dry or verify' );
}
