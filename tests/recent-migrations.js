/* The real recent migration renderer must distinguish selected scope from recorded results. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(__dirname+'/../assets/admin.js','utf8'),controls={};
const c={$:id=>controls[id]??={querySelectorAll:()=>[]},busy:false,session:null,presetChosen:false,activePreset:'',presetLoading:false,transferDate:stamp=>'date-'+stamp,connectionState:{selected:'one',connections:[{id:'one',name:'Harrison'}],recents:[
 {id:'first',remote_id:'one',remote_name:'Harrison <script>',direction:'pull',started_at:20,completed_at:30,status:'applied',selection:{tables:['wp_posts'],plugins:['one'],themes:[],media:'all'},scope:{plugins:[{id:'one',name:'Example <img>',version:'1.2'}]},result:{tables:1,files:12,unchanged_files:25}},
 {id:'incomplete',remote_id:'one',remote_name:'Harrison',direction:'push',started_at:40,status:'staged',selection:{plugins:['code'],themes:['child'],tables:[],media:'none'},result:{tables:0,files:7}},
 {id:'other',remote_id:'two',started_at:50,selection:{},status:'applied'}]}};
vm.createContext(c);vm.runInContext(code.slice(code.indexOf('    const esc ='),code.indexOf('    const bytes ='))+code.slice(code.indexOf('    let recentExitAnimation'),code.indexOf('    function updateSetup('))+code.slice(code.indexOf('    function recentScope('),code.indexOf('    async function reuseRecent(')),c);
c.renderRecentMigrations();const html=controls['recent-list'].innerHTML+c.connectionState.recents.map(c.recentDetails).join('');
assert(html.indexOf('data-recent-id="incomplete"')<html.indexOf('data-recent-id="first"'));assert.match(html,/data-tone="success"/);assert.match(html,/1 table/);assert.match(html,/1 plugin/);assert.match(html,/All media · unchanged files skipped/);assert.match(html,/Files copied<\/dt><dd>12/);assert.match(html,/Unchanged files skipped<\/dt><dd>25/);assert.doesNotMatch(html,/7 files copied/);assert.match(html,/Example &lt;img&gt; 1.2/);assert(!html.includes('<script>'));assert(html.includes('data-reuse-recent="other"'));assert.match(html,/Use these settings/);assert.doesNotMatch(html,/<select/);
assert.equal(controls['recent-wrap'].hidden,false,'History is visible before choosing a preset');
for(const preset of ['recent','database','']) {
 c.activePreset=preset;c.presetLoading=true;c.session={id:'incomplete'};c.renderRecentMigrations();
 assert.equal(controls['recent-wrap'].hidden,true,'History hides during active transfers');
}
c.presetLoading=false;c.session=null;c.presetChosen=true;c.renderRecentMigrations();assert.equal(controls['recent-wrap'].hidden,true,'Choosing a template hides history');c.presetChosen=false;c.connectionState.selected='none';c.renderRecentMigrations();
assert.equal(controls['recent-wrap'].hidden,false,'History includes all connections');
c.connectionState.recents.push({id:'failed',remote_id:'one',remote_name:'Remote',started_at:60,status:'failed',selection:{},result:{files:999}});
c.renderRecentMigrations();
assert.equal((controls['recent-list'].innerHTML.match(/class="csm-recent-migration"/g)||[]).length,3);
assert.match(controls['recent-list'].innerHTML,/data-tone="danger"/);assert.match(controls['recent-list'].innerHTML,/Failed/);assert.doesNotMatch(controls['recent-list'].innerHTML,/999 files copied/);
assert.doesNotMatch(controls['recent-list'].innerHTML,/data-recent-id="first"/,'Only the newest three are visible');
c.connectionState.recents=[{id:'live',remote_id:'one',started_at:70,status:'staging',selection:{}}];c.session={id:'live'};
c.renderRecentMigrations();assert.match(controls['recent-list'].innerHTML,/In progress/);
assert.match(controls['recent-list'].innerHTML,/data-tone="progress"/);
assert.match(controls['recent-list'].innerHTML,/aria-haspopup="dialog"/);
assert.doesNotMatch(controls['recent-list'].innerHTML,/<details|<summary/);
c.session=null;c.renderRecentMigrations();assert.match(controls['recent-list'].innerHTML,/Incomplete/,'An abandoned preparation is not called live');
const profile={id:'actual',direction:'pull',remote_id:'one',status:'applied',started_at:1,selection:{plugins:['one']},scope:{plugins:[{id:'one',name:'Example plugin'}]},result:{tables:1,files:2,transferred:{tables:['wp_posts'],plugins:{one:{copied:2,unchanged:3}},themes:{},media:{copied:0,unchanged:0}}}};
const detail=c.recentDetails(profile);assert.match(detail,/Selected for transfer/);assert.match(detail,/Actually pulled/);assert.match(detail,/Example plugin/);assert.match(detail,/2 files copied · 3 unchanged/);assert.match(detail,/wp_posts/);
profile.status='cancelled';profile.error='<script>failure';const failed=c.recentDetails(profile);assert.match(failed,/No completed transfer was confirmed/);assert.doesNotMatch(failed,/Plugins transferred/);assert(!failed.includes('<script>'));
c.connectionState.recents=[];c.renderRecentMigrations();assert.equal(controls['recent-wrap'].hidden,true,'No empty history panel');
console.log('PASS Recent transfers stay visible, show the newest three across sites, use semantic card colors and modal details and distinguish scope from confirmed results.');

for(const direction of ['push','pull']){
 const icon=c.recentDirection(direction);assert.match(icon,new RegExp('data-direction="'+direction+'"'));assert.match(icon,/aria-hidden="true"/);assert.match(icon,direction==='push'?/M4 12h16/:/M20 12H4/);
 const item={id:'arrow',direction,remote_name:'Remote',started_at:1,status:'applied',selection:{},result:{}};
 c.connectionState.recents=[item];c.renderRecentMigrations();assert.match(controls['recent-list'].innerHTML,new RegExp('data-direction="'+direction+'"'));assert.match(c.recentDetails(item),new RegExp('data-direction="'+direction+'"'));
 assert.match(controls['recent-list'].innerHTML,direction==='push'?/Push to Remote/:/Pull from Remote/);
}
console.log('PASS Push arrows point toward remote, pull arrows toward this site; cards/details retain accessible direction text.');

const movement={id:'movement',direction:'pull',status:'applied',selection:{plugins:['copied','mixed','same'],themes:['same-theme']},result:{files:999,unchanged_files:999,transferred:{tables:[],plugins:{copied:{copied:2,unchanged:0},mixed:{copied:1,unchanged:4},same:{copied:0,unchanged:5}},themes:{'same-theme':{copied:0,unchanged:1}},media:{copied:0,unchanged:0}}}};
const movementHtml=c.recentDetails(movement);
assert.match(movementHtml,/Plugins with copied files <span>2<\/span>/);assert.match(movementHtml,/Plugins with no copied files <span>1<\/span>/);assert.match(movementHtml,/Themes with no copied files <span>1<\/span>/);assert(!movementHtml.includes('Themes with copied files'));
assert.match(movementHtml,/Files copied<\/dt><dd>3/);assert.match(movementHtml,/Unchanged files skipped<\/dt><dd>10/);assert(!movementHtml.includes('999'));
assert(!/<details[^>]*\sopen(?:[\s=>])/.test(movementHtml),'Every selected/result disclosure starts closed');
assert(movementHtml.indexOf('Actually pulled')<movementHtml.indexOf('Selected for transfer'),'Confirmed movement leads the details');
console.log('PASS Actual component counts include only copied files, unchanged-only components are separate, accurate totals override stale summaries, and every group starts closed.');

const enabledEmpty={id:'enabled-empty',direction:'pull',status:'applied',selection:{enabled_components:['tables','plugins','themes'],tables:['wp_posts'],plugins:[],themes:[],media:'none'},result:{tables:1,files:0,transferred:{tables:['wp_posts'],plugins:{},themes:{},media:{copied:0,unchanged:0}}}};
const enabledHtml=c.recentDetails(enabledEmpty);
assert.match(enabledHtml,/Plugins enabled \(0 selected\)/);assert.match(enabledHtml,/Themes enabled \(0 selected\)/);
assert.match(enabledHtml,/Enabled · no individual plugins selected/);assert.match(enabledHtml,/Enabled · no individual themes selected/);
assert.match(enabledHtml,/Matching versions and downgrades are not selected by default/);
assert.doesNotMatch(enabledHtml,/Plugins with copied files|Themes with copied files|<details[^>]*\sopen/);
assert.match(enabledHtml,/Files copied<\/dt><dd>0/);
const oldEmpty=c.recentDetails({...enabledEmpty,selection:{tables:['wp_posts'],plugins:[],themes:[],media:'none'}});
assert.doesNotMatch(oldEmpty,/Plugins enabled|Themes enabled|no individual plugins selected/,'Older records must not invent enabled sections');
console.log('PASS Enabled sections with zero individual selections remain visible in history without claiming files were transferred; legacy records retain their known scope.');

(async()=>{
 const wrap=controls['recent-wrap'],animations=[];wrap.hidden=false;wrap.style={};wrap.getBoundingClientRect=()=>({height:83});
 c.session=null;c.presetChosen=false;c.matchMedia=()=>({matches:false});c.getComputedStyle=()=>({marginBottom:'16px'});
 wrap.animate=(frames,options)=>{
  assert.equal(frames[0].height,'83px');assert.equal(frames[1].height,'0px');assert.equal(options.duration,180);
  let resolve,reject;const animation={finished:new Promise((yes,no)=>{resolve=yes;reject=no;}),cancel(){this.cancelled=true;reject(new Error('cancelled'));},finish(){resolve();}};animations.push(animation);return animation;
 };
 c.presetChosen=true;c.syncRecentVisibility();c.syncRecentVisibility();assert.equal(animations.length,1);assert.equal(wrap.hidden,false);assert.equal(wrap.inert,true);
 animations[0].finish();await Promise.resolve();assert.equal(wrap.hidden,true);assert.equal(wrap.style.overflow,'');
 c.presetChosen=false;c.syncRecentVisibility();assert.equal(wrap.hidden,false);assert.equal(wrap.inert,false);
 c.presetChosen=true;c.syncRecentVisibility();c.presetChosen=false;c.syncRecentVisibility();await Promise.resolve();assert.equal(animations[1].cancelled,true);assert.equal(wrap.hidden,false,'A reset cancels the exit without hiding restored history');
 c.matchMedia=()=>({matches:true});c.presetChosen=true;c.syncRecentVisibility();assert.equal(wrap.hidden,true);assert.equal(animations.length,2,'Reduced motion hides immediately');
 console.log('PASS History exit collapses/fades once, removes hidden content from interaction, respects reduced motion and cancels safely on reset.');
})().catch(error=>{console.error(error);process.exitCode=1;});
