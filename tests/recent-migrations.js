/* The real recent migration renderer must distinguish selected scope from recorded results. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(__dirname+'/../assets/admin.js','utf8'),controls={};
const c={$:id=>controls[id]??={querySelectorAll:()=>[]},busy:false,session:null,activePreset:'',presetLoading:false,transferDate:stamp=>'date-'+stamp,connectionState:{selected:'one',connections:[{id:'one',name:'Harrison'}],recents:[
 {id:'first',remote_id:'one',remote_name:'Harrison <script>',direction:'pull',started_at:20,completed_at:30,status:'applied',selection:{tables:['wp_posts'],plugins:['one'],themes:[],media:'all'},scope:{plugins:[{id:'one',name:'Example <img>',version:'1.2'}]},result:{tables:1,files:12,unchanged_files:25}},
 {id:'incomplete',remote_id:'one',remote_name:'Harrison',direction:'push',started_at:40,status:'staged',selection:{plugins:['code'],themes:['child'],tables:[],media:'none'},result:{tables:0,files:7}},
 {id:'other',remote_id:'two',started_at:50,selection:{},status:'applied'}]}};
vm.createContext(c);vm.runInContext(code.slice(code.indexOf('    const esc ='),code.indexOf('    const bytes ='))+code.slice(code.indexOf('    function recentScope('),code.indexOf('    async function reuseRecent(')),c);
c.renderRecentMigrations();const html=controls['recent-list'].innerHTML+c.connectionState.recents.map(c.recentDetails).join('');
assert(html.indexOf('data-recent-id="incomplete"')<html.indexOf('data-recent-id="first"'));assert.match(html,/data-tone="success"/);assert.match(html,/1 table/);assert.match(html,/1 plugin/);assert.match(html,/All media · unchanged files skipped/);assert.match(html,/12 files copied.*25 unchanged files skipped/);assert.doesNotMatch(html,/7 files copied/);assert.match(html,/Example &lt;img&gt; 1.2/);assert(!html.includes('<script>'));assert(html.includes('data-reuse-recent="other"'));assert.match(html,/Use these settings/);assert.doesNotMatch(html,/<select/);
assert.equal(controls['recent-wrap'].hidden,false,'History is visible before choosing a preset');
for(const preset of ['recent','database','']) {
 c.activePreset=preset;c.presetLoading=true;c.session={id:'incomplete'};c.renderRecentMigrations();
 assert.equal(controls['recent-wrap'].hidden,false,'History stays visible through setup and active transfers');
}
c.presetLoading=false;c.session=null;c.connectionState.selected='none';c.renderRecentMigrations();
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
