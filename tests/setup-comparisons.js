/* Execute the real background queue: serial, nonblocking, cancellable at checkpoints, and route-safe. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(__dirname+'/../assets/admin.js','utf8'),controls={};
const $=id=>controls[id]??=({checked:false,value:'',textContent:''});$('remote-site').value='a';$('media-mode').value='all';
const local={bounded_work:2,media_compare:1,metadata_compare:1,plugins:[{id:'one',name:'One'},{id:'two',name:'Two'},{id:'protected',protected:true},{id:'missing',name:'Missing locally or remotely'}],themes:[]},remote={bounded_work:2,media_compare:1,metadata_compare:1,plugins:[{id:'one'},{id:'two'}],themes:[]};
const pending=[],inputs=[{value:'one',checked:true},{value:'two',checked:false}],waits=[];let active=0,maxActive=0;
const c={$,AbortController,presetsAvailable:()=>true,sites:{local,remote},session:null,busy:false,transferView:false,inventoryLoading:false,inventoryError:'',presetChosen:false,comparisonGeneration:0,comparisonState:null,comparisonPromise:Promise.resolve(),direction:()=> 'push',crypto:{randomUUID:()=> 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'},components(){},lockSelection(){},updateSelection(){},document:{querySelectorAll:s=>s.includes('plugins')?inputs.filter(i=>!s.includes(':checked')||i.checked):[]},api(op,data,generation,controller){active++;maxActive=Math.max(maxActive,active);let settled=false;return new Promise((resolve,reject)=>{const finish=(fn,value)=>{if(!settled){settled=true;active--;fn(value);}};controller.signal.addEventListener('abort',()=>finish(reject,Error('Aborted')));pending.push({op,data,controller,resolve:v=>finish(resolve,v),reject:e=>finish(reject,e)});});}};
c.setTimeout=(fn,ms)=>{waits.push(ms);Promise.resolve().then(fn);return 1;};c.clearTimeout=()=>{};
c.migrateVisible=true;
vm.createContext(c);vm.runInContext(code.slice(code.indexOf('    function comparisonRelevant('),code.indexOf('    function renderConnections(')),c);
assert(!code.includes("'compare_component'"),'Code setup has no file comparison requests');assert(!fs.readFileSync(__dirname+'/../includes/admin.php','utf8').includes('data-verify-matching'),'File-comparison controls are deferred to transfer');
const tick=async()=>{for(let i=0;i<20;i++)await Promise.resolve();};
(async()=>{
 c.migrateVisible=false;c.startComparisons();await tick();assert.equal(pending.length,0,'Hidden migration selection does not issue background peer calls');c.migrateVisible=true;
 c.presetsAvailable=()=>false;c.startComparisons();await tick();assert.equal(pending.length,0,'Endpoint errors and version conflicts block background requests');c.presetsAvailable=()=>true;
 remote.metadata_compare=0;c.startComparisons();await tick();assert.equal(pending.length,0,'Old hash-comparison peers receive no background file requests');remote.metadata_compare=1;
 c.startComparisons();await tick();assert.equal(pending.length,0,'Opening setup does not compare plugin/theme files');
 c.presetChosen=true;$('enable-plugins').checked=true;$('enable-themes').checked=true;c.startComparisons();await c.comparisonPromise;assert.equal(pending.length,0,'Selecting code does not compare plugin/theme files');
 $('enable-media').checked=true;c.startComparisons();c.startComparisons();await tick();assert.equal(pending.length,1);assert.equal(pending[0].op,'warm_media');
 c.busy=true;await c.pauseComparisons();assert(pending[0].controller.signal.aborted);assert.equal(pending.length,1);
 c.busy=false;c.startComparisons();await tick();pending[1].resolve({stats:{files_selected:3}});await c.comparisonPromise;assert.match($('media-comparison-status').textContent,/3 media files new or different/);
 c.invalidateComparisons();c.startComparisons();await tick();const oldInventory=c.sites;c.sites={local:{plugins:[],themes:[]},remote:{plugins:[],themes:[]}};pending[2].resolve({stats:{files_selected:99}});await c.comparisonPromise;assert.doesNotMatch($('media-comparison-status').textContent,/99 media/);
 c.sites=oldInventory;c.startComparisons();await tick();pending[3].reject(Object.assign(Error('Rate limited'),{retryAfter:30}));await c.comparisonPromise;assert(c.comparisonState.throttled);c.startComparisons();await tick();assert.equal(pending.length,4);
 assert(pending.every(call=>call.op==='warm_media'),'No automatic component comparison calls');assert.equal(maxActive,1);
 console.log('PASS Version-only code setup performs no component requests; media warmup retains cancellation, serialization, stale-route and cooldown protection.');
})().catch(e=>{console.error(e);process.exitCode=1;});
