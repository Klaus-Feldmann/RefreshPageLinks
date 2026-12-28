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

use AEWI\RefreshPageLinks\BatchPlan;
use MediaWiki\Registration\ExtensionRegistry;
$prefix = 'RPL-web-' . random_int( 100000, 999999 );
$plan = static function ( Title $title, string $scope ) use ( $api ) {
	[ $id, $rev ] = Refresher::state( $title );
	return $api( [ 'action' => 'refreshpagelinksplan', 'title' => $title->getPrefixedText(),
		'pageid' => $id, 'revid' => $rev, 'scope' => $scope ] )['refreshpagelinksplan']['pages'];
};
$ids = static function ( array $pages ) {
	return array_column( $pages, 'pageid' );
};
$edit( "Help:$prefix", 'Root' );
$edit( "Help:$prefix/A", 'Child' );
$edit( "Help:$prefix/A/1", 'Grandchild' );
$edit( "Help:$prefix/B", 'Sibling' );
$edit( "Help:{$prefix}X/A", 'Not a descendant' );
$help = Title::newFromText( "Help:$prefix" );
$child = Title::newFromText( "Help:$prefix/A" );
$grandchild = Title::newFromText( "Help:$prefix/A/1" );
$sibling = Title::newFromText( "Help:$prefix/B" );
$helpPlan = $plan( $help, 'subpages' );
rplCheck( $ids( $helpPlan ) === [ Refresher::state( $grandchild )[0], Refresher::state( $child )[0],
	Refresher::state( $sibling )[0], Refresher::state( $help )[0] ], 'subpage plan: deeper descendants first, root last, prefix exact' );

$edit( "Category:$prefix", 'Category root' );
$edit( "Template:$prefix", "[[Category:$prefix]]" );
$edit( "$prefix-member", "{{" . $prefix . "}}" );
$edit( "Category:$prefix-subcat", "[[Category:$prefix]]" );
$edit( "$prefix-indirect", "[[Category:$prefix-subcat]]" );
$cat = Title::newFromText( "Category:$prefix" );
$member = Title::newFromText( "$prefix-member" );
$subcat = Title::newFromText( "Category:$prefix-subcat" );
$indirect = Title::newFromText( "$prefix-indirect" );
$edit( "Template:$prefix", "No category now" );
$catPlan = $plan( $cat, 'category' );
rplCheck( $ids( $catPlan ) === [ Refresher::state( $member )[0], Refresher::state( $subcat )[0],
	Refresher::state( $cat )[0] ], 'category plan: stale direct membership included, indirect excluded, root last' );
rplCheck( !in_array( Refresher::state( $indirect )[0], $ids( $catPlan ), true ), 'no recursive category traversal' );
$cats = static function ( $id ) use ( $db ) {
	return $db->newSelectQueryBuilder()->select( 'lt_title' )->from( 'categorylinks' )
		->join( 'linktarget', null, 'lt_id=cl_target_id' )->where( [ 'cl_from' => $id ] )
		->caller( __METHOD__ )->fetchFieldValues();
};
rplCheck( in_array( $prefix, $cats( Refresher::state( $member )[0] ), true ), 'read-only plan has not refreshed stale member' );
$ordinary = $services->getUserFactory()->newFromName( $prefix . '-user' );
$ordinary->addToDatabase();
$flush();
rplCheck( !BatchPlan::build( $ordinary, $cat, ...[ ...Refresher::state( $cat ), 'category' ] )->isOK(), 'unauthorized plan denied' );
$catState = Refresher::state( $cat );
rplCheck( BatchPlan::DEFAULT_PAGES === 1000 && BatchPlan::MAX_PAGES === 1000 && BatchPlan::SELECTION_LIMITS === [100,250,500,1000] && BatchPlan::MAX_MAINTENANCE_PAGES === 5000, 'four interactive options, UAI maximum unchanged' );
$overflow = BatchPlan::buildForMaintenance( $admin, $cat, ...[ ...$catState, 'category', 2 ] )->getValue();
rplCheck( !$overflow['complete'] && $overflow['limitExceeded'] && $overflow['pages'] === [], 'overflow requires explicit consent' );
$partial = BatchPlan::buildForMaintenance( $admin, $cat, ...[ ...$catState, 'category', 2, true ] )->getValue();
rplCheck( !$partial['complete'] && $ids( $partial['pages'] ) === array_slice( $ids( $catPlan ), 0, 2 ), 'partial selection excludes root' );
$complete = BatchPlan::buildForMaintenance( $admin, $cat, ...[ ...$catState, 'category', 3, true ] )->getValue();
rplCheck( $complete['complete'] && $ids( $complete['pages'] ) === $ids( $catPlan ), 'exact complete selection still includes root' );
rplCheck( !BatchPlan::build( $admin, $cat, $catState[0], $catState[1] + 1, 'category' )->isOK(), 'stale root plan denied' );
rplCheck( !BatchPlan::build( $admin, $help, ...[ ...Refresher::state( $help ), 'category' ] )->isOK(), 'wrong scope denied' );
foreach ( $catPlan as $page ) {
	$result = $api( [ 'action' => 'refreshpagelinks', 'title' => $page['title'], 'pageid' => $page['pageid'],
		'revid' => $page['revid'], 'token' => $token, 'assert' => 'user' ] )['refreshpagelinks'];
	rplCheck( $result['status'] === 'confirmed', 'API refresh confirmed: ' . $page['title'] );
	rplCheck( Refresher::state( Title::newFromText( $page['title'] ) ) === [ $page['pageid'], $page['revid'] ],
		'revision and ID unchanged' );
}
rplCheck( !in_array( $prefix, $cats( Refresher::state( $member )[0] ), true ), 'stale member repaired' );
rplCheck( in_array( "$prefix-subcat", $cats( Refresher::state( $indirect )[0] ), true ), 'indirect page unchanged' );
if ( ExtensionRegistry::getInstance()->isLoaded( 'Class' ) ) {
	$ns = \MediaWiki\Extension\Class\Hooks::namespaceId();
	$classRoot = Title::makeTitle( $ns, "$prefix-class" );
	$classSub = Title::makeTitle( $ns, "$prefix-class-sub" );
	$classMember = Title::newFromText( "$prefix-class-member" );
	$classIndirect = Title::newFromText( "$prefix-class-indirect" );
	$edit( $classRoot->getPrefixedText(), 'Class root' );
	$edit( $classSub->getPrefixedText(), '[[' . $classRoot->getPrefixedText() . ']]' );
	$edit( $classMember->getPrefixedText(), '[[' . $classRoot->getPrefixedText() . ']]' );
	$edit( $classIndirect->getPrefixedText(), '[[' . $classSub->getPrefixedText() . ']]' );
	rplCheck( in_array( 'class', BatchPlan::scopes( $classRoot ), true ), 'optional Class scope detected' );
	$classPlan = $plan( $classRoot, 'class' );
	rplCheck( $ids( $classPlan ) === [ Refresher::state( $classSub )[0], Refresher::state( $classMember )[0],
		Refresher::state( $classRoot )[0] ], 'Class direct entries and subclass, root last, indirect excluded' );
	foreach ( $classPlan as $page ) {
		$result = $api( [ 'action' => 'refreshpagelinks', 'title' => $page['title'], 'pageid' => $page['pageid'],
			'revid' => $page['revid'], 'token' => $token, 'assert' => 'user' ] )['refreshpagelinks'];
		rplCheck( $result['status'] === 'confirmed', 'Class API refresh confirmed: ' . $page['title'] );
	}
} else {
	rplCheck( !in_array( 'class', BatchPlan::scopes( $cat ), true ), 'standalone without Class' );
}
echo "ALL WEB BATCH TESTS PASS\n";

use AEWI\RefreshPageLinks\BatchStore;
use AEWI\RefreshPageLinks\BatchError;
$rootTitle = Title::newFromText( "Category:$prefix-durable" );
$edit( $rootTitle->getPrefixedText(), 'Batch root' );
for ( $i = 0; $i < 3; $i++ ) { $edit( "$prefix-durable-$i", "[[Category:$prefix-durable]]" ); }
[ $rootId, $rootRev ] = Refresher::state( $rootTitle );
$previewParams = [ 'action' => 'refreshpagelinksplan', 'title' => $rootTitle->getPrefixedText(),
	'pageid' => $rootId, 'revid' => $rootRev, 'scope' => 'category', 'formatversion' => 2 ];
$preview = $api( $previewParams )['refreshpagelinksplan'];
foreach ([100,250,500,1000] as $limit) {
	rplCheck( $api($previewParams + ['limit'=>$limit])['refreshpagelinksplan']['complete'], 'interactive option accepted: ' . $limit );
}
try { $api($previewParams + ['limit'=>333]); throw new RuntimeException('Invalid limit accepted'); }
catch (ApiUsageException $e) { rplCheck(true,'invalid interactive option rejected'); }
rplCheck( $preview['complete'] && count( $preview['pages'] ) === 4 &&
	preg_match( '/^[0-9a-f]{64}$/D', $preview['planhash'] ), 'exact browser preview with hash' );
$batch = static function ( string $operation, array $params = [] ) use ( $rootId, $api, $token ) {
	return $api( $params + [ 'action' => 'refreshpagelinksbatch', 'operation' => $operation,
		'pageid' => $rootId, 'token' => $token, 'assert' => 'user', 'formatversion' => 2 ] )['refreshpagelinksbatch'];
};
$denied = static function ( callable $f ) {
	try { $f(); return false; } catch ( ApiUsageException | BatchError $e ) { return true; }
};
rplCheck( $batch('status')['state'] === 'none', 'no batch before confirmation' );
rplCheck( $denied( fn () => $batch('create', [ 'revid' => $rootRev, 'scope' => 'category', 'planhash' => str_repeat('0',64) ] ) ),
	'wrong preview hash rejected' );
$created = $batch( 'create', [ 'revid' => $rootRev, 'scope' => 'category', 'planhash' => $preview['planhash'] ] );
$id = $created['id'];
rplCheck( $created['state'] === 'ready' && $created['next'] === 0 && $created['total'] === 4, 'confirmed selection persisted before any update' );
rplCheck( $denied( fn () => $batch('create', [ 'revid' => $rootRev, 'scope' => 'category', 'planhash' => $preview['planhash'] ] ) ),
	'active plan cannot be replaced' );
rplCheck( $denied( fn () => (new BatchStore( $ordinary ))->status( $rootId ) ), 'unprivileged user cannot access batch' );
rplCheck( $batch('pause', ['batchid'=>$id])['state'] === 'paused', 'pause persists' );
rplCheck( $denied( fn () => $batch('run', ['batchid'=>$id,'expectednext'=>0]) ), 'paused batch cannot execute' );
rplCheck( $batch('resume', ['batchid'=>$id])['state'] === 'ready', 'explicit resume' );
$done = $batch('run', ['batchid'=>$id,'expectednext'=>0]);
rplCheck( $done['state'] === 'done' && $done['counts']['confirmed'] === 4, 'server package confirms all four pages' );
$reread = $batch('status');
rplCheck( $reread['id'] === $id && $reread['next'] === 4, 'lost response recoverable by status and same batch id' );
rplCheck( $denied( fn () => $batch('run', ['batchid'=>$id,'expectednext'=>0]) ), 'stale package cannot replay' );
$report = $batch('report', ['batchid'=>$id,'offset'=>0]);
rplCheck( count($report['items']) === 4 && $report['items'][3]['title'] === $rootTitle->getPrefixedText(),
	'persisted report root last' );
foreach ( $preview['pages'] as $entry ) {
	rplCheck( Refresher::state(Title::newFromText($entry['title'])) === [$entry['pageid'],$entry['revid']], 'no content revision change' );
}
$second = $batch('create',['revid'=>$rootRev,'scope'=>'category','planhash'=>$preview['planhash']]);
rplCheck( $second['id'] !== $id, 'only confirmed new plan replaces completed batch' );
rplCheck( $denied( fn () => $batch('report',['batchid'=>$id,'offset'=>0]) ), 'old batch ID not reused' );
$edit( "$prefix-durable-0", 'Changed after preview' );
$halted = $batch('run',['batchid'=>$second['id'],'expectednext'=>0]);
rplCheck( $halted['state'] === 'halted' && $halted['counts']['changed'] === 1 && $halted['rootDeferred'], 'changed member halts, root deferred' );
rplCheck( $denied( fn () => $batch('resume',['batchid'=>$second['id']]) ), 'halted batch not silently resumed' );
rplCheck( $batch('close',['batchid'=>$second['id']])['state'] === 'closed', 'explicit permanent closure' );
$preview = $api($previewParams)['refreshpagelinksplan'];
$third = $batch('create',['revid'=>$rootRev,'scope'=>'category','planhash'=>$preview['planhash']]);
// Simulate a process crash after a durable claim, without touching any wiki page.
$db->newUpdateQueryBuilder()->update('rpl_batch')->set([
	'rplb_state'=>'running','rplb_inflight'=>0,'rplb_token'=>str_repeat('f',32),'rplb_updated'=>time()-BatchStore::STALE_SECONDS-1
])->where(['rplb_id'=>$third['id']])->caller(__FILE__)->execute();
$flush();
rplCheck( $batch('status')['stale'] && $batch('status')['inflight'] === 0, 'interrupted claim remains visible' );
rplCheck( $denied(fn()=> $batch('resume',['batchid'=>$third['id']])) &&
	$denied(fn()=> $batch('run',['batchid'=>$third['id'],'expectednext'=>0])), 'unknown in-flight item never automatically replayed' );
rplCheck( $batch('close',['batchid'=>$third['id']])['state'] === 'closed', 'explicit stale claim closure' );
$fourth = $batch('create',['revid'=>$rootRev,'scope'=>'category','planhash'=>$preview['planhash']]);
$db->newUpdateQueryBuilder()->update('rpl_batch')->set([
	'rplb_state'=>'running','rplb_inflight'=>-1,'rplb_token'=>str_repeat('f',32),'rplb_updated'=>time()-BatchStore::STALE_SECONDS-1
])->where(['rplb_id'=>$fourth['id']])->caller(__FILE__)->execute();
$flush();
rplCheck( $batch('resume',['batchid'=>$fourth['id']])['state'] === 'ready', 'stale package with no claim safely resumes' );
rplCheck( $batch('run',['batchid'=>$fourth['id'],'expectednext'=>0])['state'] === 'done', 'resumed stored plan completes' );
echo "ALL DURABLE RPL BATCH TESTS PASS\n";

// Optional larger fixture; intentionally not part of quick regression runs.
if ( getenv('RPL_LARGE_FIXTURE') === '1' ) {
	$large = "Category:$prefix-large";
	$edit($large,'Root');
	for ($i=0; $i<1001; $i++) {
		$edit("$prefix-large-$i", "[[$large]]");
	}
	$largeTitle = Title::newFromText($large);
	[$largeId,$largeRev] = Refresher::state($largeTitle);
	$lp = ['action'=>'refreshpagelinksplan','title'=>$large,'pageid'=>$largeId,'revid'=>$largeRev,'scope'=>'category','formatversion'=>2];
	$notice = $api($lp)['refreshpagelinksplan'];
	rplCheck( !$notice['complete'] && !$notice['pages'] && (int)$notice['limit']===1000, 'real 1001 members: overflow notice' );
	$preview = $api($lp+['allowpartial'=>true])['refreshpagelinksplan'];
	rplCheck( !$preview['complete'] && count($preview['pages'])===1000 &&
		!in_array($largeId,$ids($preview['pages']),true),'real 1000 member partial preview without root' );
	$largeBatch = static function(string $op,array $params=[]) use($largeId,$api,$token){
		return $api($params+['action'=>'refreshpagelinksbatch','operation'=>$op,'pageid'=>$largeId,'token'=>$token,'formatversion'=>2])['refreshpagelinksbatch'];
	};
	$view=$largeBatch('create',['revid'=>$largeRev,'scope'=>'category','allowpartial'=>true,'planhash'=>$preview['planhash']]);
	$packages=0;
	while($view['state']==='ready'){
		$oldNext=$view['next'];
		$view=$largeBatch('run',['batchid'=>$view['id'],'expectednext'=>$oldNext]);
		rplCheck($view['next']>$oldNext && $view['next']-$oldNext<=100,'real package advances distinctly by at most 100');
		$packages++;
		if($packages===1 && $view['state']==='ready'){
			rplCheck($largeBatch('pause',['batchid'=>$view['id']])['state']==='paused','real large run paused at checkpoint');
			$view=$largeBatch('resume',['batchid'=>$view['id']]);
			rplCheck($view['next']>$oldNext,'real large run resumes without replay');
		}
	}
	rplCheck($view['state']==='done' && $view['next']===1000 && $view['counts']['confirmed']===1000 &&
		$packages>=10, 'all 1000 native refreshes confirmed across packages');
	$offset=0;$reported=0;
	do {
		$rv=$largeBatch('report',['batchid'=>$view['id'],'offset'=>$offset]);
		$reported+=count($rv['items']);
		$offset=$rv['nextOffset']??null;
	}while($offset!==null);
	rplCheck($reported===1000,'all 1000 persisted outcomes paginated without loss');
	rplCheck(Refresher::state($largeTitle)===[$largeId,$largeRev],'root identity and revision unchanged');
	echo "ALL LARGE RPL BATCH TESTS PASS ($packages packages)\n";
}
