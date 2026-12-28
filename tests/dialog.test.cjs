/* Browser-controller tests: simulated durable server, no live writes. */
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const vm = require( 'node:vm' );
const document = {};
const source = fs.readFileSync( __dirname + '/../resources/refresh.js', 'utf8' );
class Element {
	constructor( tag ) { this.tag = tag; this.children = []; this.attributes = {}; }
	append( ...els ) { this.children.push( ...els ); return this; }
	text( value ) { this.value = value; return this; }
	attr( name, value ) { this.attributes[ name ] = value; return this; }
	removeAttr( name ) { delete this.attributes[ name ]; return this; }
	remove() { this.removed = true; return this; }
	prop( name, value ) { this.attributes[ name ] = value; return this; }
	after( el ) { this.afterElement = el; return this; }
	toggle( value ) { this.visible = value; return this; }
	val( value ) {
		if ( value !== undefined ) { this.selected = value; return this; }
		return this.selected ?? this.children[0]?.attributes?.value;
	}
}
const root = { title: 'Category:Test', pageid: 10, revid: 20 };
const one = { title: 'First', pageid: 11, revid: 21 };
const two = { title: 'Second', pageid: 12, revid: 22 };
const id = 'a'.repeat(32), hash = 'b'.repeat(64);
const result = ( status ) => ( { status, categories: {
	before: 1, after: 1, added: [ 'Category:<test>' ], removed: [ 'Category:Old' ], addedCount: 1, removedCount: 1
} } );
const emptyCounts = () => ({ confirmed:0,pending:0,changed:0,failed:0,unknown:0 });
function setup( { scopes = [], select = 'category', selectionLimit = 1000, decisions = [ true, true ],
	responses = [], plan = [ one, two, root ], plans = [], lost = false, stopAfterPackage = false, packageSize = 100 } = {} ) {
	let handler, stopped, dialog, snapshot, batch, processed = [], lostOnce = lost;
	const sent = [], gets = [], confirms = [], operations = [];
	Element.prototype.on = function ( event, ...args ) {
		if ( this.tag === '<button>' && this.value === 'refreshpagelinks-stop-package' ) { stopped = args[ 0 ]; }
		else if ( this.tag === document ) { handler = args[ 1 ]; }
		else { this[ 'on' + event ] = args[0]; }
		return this;
	};
	const $ = ( arg ) => arg instanceof Element ? arg : new Element( arg );
	const config = { wgPageName: root.title, wgArticleId: 10, wgCurRevisionId: 20,
		wgUserName: 'Admin', wgRefreshPageLinksScopes: scopes, wgRefreshPageLinksMaxPages: 1000,
		wgRefreshPageLinksDefaultPages: 1000, wgRefreshPageLinksSelectionLimits: [100,250,500,1000] };
	const view = () => JSON.parse(JSON.stringify(batch || {state:'none'}));
	const mw = {
		msg: ( ...args ) => args.join( ':' ),
		util: { getUrl: ( name ) => '/wiki/' + name },
		config: { get: ( key ) => config[ key ] },
		Api: class {
			postWithToken( token, args ) {
				sent.push( { token, ...args } );
				if (args.action === 'refreshpagelinks') {
					return Promise.resolve({refreshpagelinks:responses.shift() || result('confirmed')});
				}
				operations.push(args.operation);
				switch (args.operation) {
					case 'status': break;
					case 'create':
						assert.equal(args.planhash, hash);
						batch = {id,state:'ready',scope:select,complete:snapshot.complete,
							total:snapshot.pages.length,next:0,inflight:-1,counts:emptyCounts(),rootDeferred:snapshot.complete};
						processed=[]; break;
					case 'pause': batch.state='paused';break;
					case 'resume': batch.state='ready';break;
					case 'close': batch.state='closed';break;
					case 'run': {
						assert.equal(args.expectednext,batch.next);
						for(let i=0;i<packageSize && batch.next<batch.total;i++){
							const p=snapshot.pages[batch.next];
							if(batch.complete && batch.next===batch.total-1 && batch.counts.pending){
								batch.state='halted';break;
							}
							const r=responses.shift()||result('confirmed');
							processed.push(p.pageid);batch.counts[r.status]++;batch.next++;
							if(['failed','changed'].includes(r.status)){batch.state='halted';break;}
						}
						if(batch.next===batch.total && batch.state!=='halted')batch.state='done';
						batch.rootDeferred=batch.complete && batch.next<batch.total;
						if(stopAfterPackage && stopped)stopped();
						if(lostOnce){lostOnce=false;return Promise.reject('http');}
						break;
					}
					case 'report': return Promise.resolve({refreshpagelinksbatch:{items:[],nextOffset:null}});
					default: throw new Error('unknown op');
				}
				return Promise.resolve({refreshpagelinksbatch:view()});
			}
			get( args ) {
				gets.push(args);
				snapshot={ planhash:hash, ...(plans.shift() || {scope:select,pages:plan,complete:true}) };
				return Promise.resolve({refreshpagelinksplan:snapshot});
			}
			getErrorMessage() { return new Element('error'); }
		}
	};
	function findAll(e,tag,out=[]){
		if(e?.tag===tag)out.push(e);
		for(const c of e?.children||[])findAll(c,tag,out);
		return out;
	}
	const OO={ui:{
		confirm:(body)=>{
			confirms.push(body);
			const selects=findAll(body,'<select>');
			if(selects.length===2){selects[0].val(select);selects[1].val(String(selectionLimit));}
			else if(selects.length===1){selects[0].val('resume');}
			return Promise.resolve(decisions.shift());
		},
		alert:(body,options)=>{dialog={body,options};return Promise.resolve();}
	}};
	vm.runInNewContext(source,{$,mw,OO,document});
	const link=new Element('a');
	return {click:()=>handler.call(link,{preventDefault(){}}),link,sent,gets,confirms,operations,
		dialog:()=>dialog,processed:()=>processed,batch:view,decisions};
}
(async()=>{
	let s=setup();
	await Promise.all([s.click(),s.click()]);
	assert.equal(s.sent.length,1);assert.equal(s.sent[0].token,'csrf');
	assert.ok(JSON.stringify(s.dialog().body).includes('Category:<test>'));
	assert.equal(s.link.attributes['aria-disabled'],undefined);

	s=setup({scopes:['category']});await s.click();
	assert.deepEqual(s.processed(),[11,12,10]);
	assert.deepEqual(s.operations,['status','create','run']);
	assert.equal(s.gets[0].limit,1000);
	assert.ok(JSON.stringify(s.dialog().body).includes('batch-summary:3:0:0:0:0'));

	s=setup({scopes:['category'],decisions:[true,false]});await s.click();
	assert.deepEqual(s.operations,['status']);assert.deepEqual(s.processed(),[]);

	const members=Array.from({length:1000},(_,i)=>({title:'Member '+i,pageid:100+i,revid:200+i}));
	const overflow={scope:'category',complete:false,limitExceeded:true,limit:1000,pages:[]};
	const partial={...overflow,pages:members};
	s=setup({scopes:['category'],plans:[overflow,partial],decisions:[true,true,true],responses:[result('pending')]});
	await s.click();
	assert.equal(s.processed().length,1000);
	assert.ok(!s.processed().includes(root.pageid));
	assert.equal(s.operations.filter(op=>op==='run').length,10);
	assert.equal(s.gets[1].allowpartial,true);
	assert.ok(JSON.stringify(s.dialog().body).includes('batch-partial'));
	assert.ok(!JSON.stringify(s.dialog().body).includes('batch-root-deferred'));

	s=setup({scopes:['category'],selectionLimit:250,plans:[
		{...overflow,limit:250},{...partial,limit:250,pages:members.slice(0,250)}
	],decisions:[true,true,true]});await s.click();
	assert.equal(s.gets[0].limit,250);assert.equal(s.sent.find(p=>p.operation==='create').limit,250);
	assert.equal(s.processed().length,250);

	s=setup({scopes:['category'],plans:[overflow],decisions:[true,false]});await s.click();
	assert.equal(s.gets.length,1);assert.deepEqual(s.operations,['status']);
	s=setup({scopes:['category'],plans:[overflow,partial],decisions:[true,true,false]});await s.click();
	assert.deepEqual(s.operations,['status']);
	s=setup({scopes:['category'],plans:[partial]});await s.click();
	assert.deepEqual(s.operations,['status']);
	s=setup({scopes:['category'],plan:[one,one,root]});await s.click();
	assert.deepEqual(s.operations,['status']);

	s=setup({scopes:['category'],packageSize:1,lost:true});await s.click();
	assert.deepEqual(s.operations,['status','create','run','status']);
	assert.equal(s.batch().next,1);
	s.decisions.push(true);await s.click();
	assert.deepEqual(s.processed(),[11,12,10]);
	assert.equal(s.batch().state,'done');

	s=setup({scopes:['category'],packageSize:1,stopAfterPackage:true});await s.click();
	assert.deepEqual(s.operations,['status','create','run','pause']);
	assert.equal(s.batch().next,1);assert.equal(s.batch().state,'paused');

	s=setup({scopes:['category'],responses:[result('pending')]});await s.click();
	assert.deepEqual(s.processed(),[11,12]);assert.equal(s.batch().state,'halted');

	s=setup({scopes:['category'],select:'current',decisions:[true]});await s.click();
	assert.equal(s.gets.length,0);assert.equal(s.sent.filter(p=>p.action==='refreshpagelinks').length,1);
	console.log('PASS: standalone single refresh, explicit selection and partial consent, 250/1000 limits, packages, stop, lost response recovery, root ordering and validation');
})().catch(e=>{console.error(e);process.exitCode=1;});
