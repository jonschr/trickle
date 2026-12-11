/* Exercise real row rendering and presentation helpers; no sites or network. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(__dirname+'/../assets/admin.js','utf8');
const controls={};
for(const kind of ['plugins','themes']){
 let html='',scroll=null;
 controls[kind]={querySelector:()=>scroll};
 Object.defineProperty(controls[kind],'innerHTML',{get:()=>html,set(value){html=value;scroll={scrollTop:0,scrollLeft:0};}});
}
const local={name:'This site',plugins:[{id:'up',name:'Upgrade plugin',version:'1.9',active:true},{id:'down',name:'Downgrade plugin',version:'2.1',active:false}],themes:[{id:'parent',version:'1.0',active:false},{id:'child',version:'1.0',parent:'parent',active:true}]};
const remote={name:'Saved remote',plugins:[{id:'up',name:'Upgrade plugin',version:'1.10',version_order:1,active:false},{id:'down',name:'Downgrade plugin',version:'2.0',version_order:-1,active:true},{id:'new',name:'New plugin',version:'1.0',active:true}],themes:[{id:'parent',name:'Parent',version:'1.1',version_order:1,active:false},{id:'child',name:'Child',version:'1.0',version_order:0,parent:'parent',active:true}]};
let pull=true;
const context={$:id=>controls[id],direction:()=>pull?'pull':'push',source:()=>pull?remote:local,destination:()=>pull?local:remote,selectAll:()=>'<span>Select all</span>',icon:()=>'',busy:false,session:null};vm.createContext(context);
vm.runInContext(code.slice(code.indexOf('    const esc ='),code.indexOf('    const bytes ='))+code.slice(code.indexOf('    function siteLabel('),code.indexOf('    function renderTables(')),context);
context.components('plugins');assert.match(controls.plugins.innerHTML,/data-change="upgrade"/);assert.match(controls.plugins.innerHTML,/data-change="downgrade"/);assert.match(controls.plugins.innerHTML,/New install/);assert(!controls.plugins.innerHTML.includes('csm-activation'));
assert.equal(context.versionChange({version:'1.0',version_order:0},{version:'1.0'}).kind,'same');assert.equal(context.versionChange({version:'branch',version_order:null},{version:'1.0'}).kind,'different');
assert.equal(context.versionChange({version:'1.0',version_order:1,protected:true},{version:'0.9'}).kind,'protected');
remote.plugins[0].update=local.plugins[0].update='1.11';context.components('plugins');assert(!controls.plugins.innerHTML.includes('Update available:'));
local.plugins[0].version_order=-1;local.plugins[1].version_order=1;pull=false;context.components('plugins');assert.match(controls.plugins.innerHTML,/data-change="downgrade"/);assert.match(controls.plugins.innerHTML,/data-change="upgrade"/);
remote.plugins[0].name='<img src=x onerror=alert(1)>';pull=true;context.components('plugins');assert(!controls.plugins.innerHTML.includes('<img'));assert(controls.plugins.innerHTML.includes('&lt;img'));
context.components('themes');assert.match(controls.themes.innerHTML,/Parent/);
const markup=controls.themes.innerHTML;
assert.match(markup,/csm-destination-version/);
assert(!markup.includes('csm-change-label'));
assert.match(markup,/Upgrade/);
console.log('PASS Source → destination cells: upgrades, downgrades, installs, protected rows, no available-update noise, direction reversal and escaped names.');
for(const isPull of [true,false]){
 pull=isPull;const src=isPull?remote:local;
 src.plugins.push({id:'symlink',name:'Linked plugin',version:'1',protected:true,protected_reason:"This plugin contains symlinks and can't be transferred."});
 context.components('plugins');const row=controls.plugins.innerHTML.match(/<div class="csm-component csm-code-component" data-change="protected"[^]*?<\/div>/)[0];
 assert.match(row,/data-protected="true"[^>]* disabled/);assert(!row.includes(' checked'));assert.match(row,/This plugin contains symlinks/);assert.match(row,/Protected/);assert(!row.includes('csm-version-endpoint'));
 assert(row.indexOf('csm-blocked-reason')>row.indexOf('csm-source-version'),'Protection note follows both version cells in either direction');
}
console.log('PASS Symlink rows lock and deselect in both directions with a visible reason.');
// Recent settings and retained selections cannot re-check protected rows.
const inputs=[{value:'linked',dataset:{kind:'plugins',protected:'true'},checked:true},{value:'ordinary',dataset:{kind:'plugins'},checked:false}];
const restoreContext={document:{querySelectorAll:selector=>selector==='input[data-kind]'?inputs:selector==='input[data-kind="plugins"]'?inputs:[]},$:()=>({}),componentKinds:[],showComponent(){},renderReplacements(){},renderMedia(){},updateSelection(){},sites:{},session:null,source:()=>({plugins:[],themes:[]}),direction:()=> 'push'};
vm.createContext(restoreContext);vm.runInContext(code.slice(code.indexOf('    function restoreSelection('),code.indexOf('    let mediaAnchor')),restoreContext);
for(const strict of [true,false]){restoreContext.restoreSelection({plugins:['linked','ordinary'],themes:[],tables:[],media:'none'},strict);assert(!inputs[0].checked);assert(inputs[1].checked);}
restoreContext.presetChosen=false;
assert.throws(()=>restoreContext.restoreSelection({plugins:['absent']},true),/absent/);
assert.equal(restoreContext.presetChosen,false,'A failed recent selection must leave templates and history available');
console.log('PASS Restoring settings deselects protected rows and still rejects missing components.');

remote.plugins.push({id:'linked-approved',name:'Approved linked plugin',version:'1.0',symlinks:true,protected:true,protected_reason:'This plugin contains symlinks.'});
pull=true;context.components('plugins');assert.match(controls.plugins.innerHTML,/data-follow-links="linked-approved"/);
remote.plugins.at(-1).follow_symlinks=true;context.components('plugins');const approved=controls.plugins.innerHTML.match(/<label[^]*?value="linked-approved"[^]*?<\/label>/)[0].split('<label').at(-1);assert.match(approved,/data-protected="false"/);assert(!approved.includes('data-follow-links="linked-approved"'));
console.log('PASS Only explicit per-component approval unlocks a linked source row.');
let rebuilt=[];restoreContext.source=()=>remote;restoreContext.components=kind=>rebuilt.push(kind);remote.plugins.at(-1).follow_symlinks=true;restoreContext.restoreSelection({plugins:['linked','ordinary'],themes:[],tables:[],media:'none'},false);assert.equal(remote.plugins.at(-1).follow_symlinks,undefined);assert(rebuilt.includes('plugins'));
console.log('PASS Loading saved settings revokes previous source-link approval.');

for(const isPull of [false,true]){
 pull=isPull;
 for(const kind of ['plugins','themes']){
  context.components(kind);const html=controls[kind].innerHTML;
  const headings=html.slice(0,html.indexOf('<div class="csm-component'));
  const firstRole=isPull?'Destination':'Source',secondRole=isPull?'Source':'Destination';
  assert(headings.indexOf('>'+firstRole+'<')<headings.indexOf('>'+secondRole+'<'),'Comparison headers follow local then remote');
  assert(headings.indexOf('This site')<headings.indexOf('Saved remote'),'Site labels follow the site cards');
  const row=html.slice(html.indexOf('<div class="csm-component'));
  assert((row.indexOf('class="csm-destination-version"')<row.indexOf('class="csm-source-version"'))===isPull,'Version cells follow their headers in both directions');
 }
}
console.log('PASS Plugin and theme columns keep this site first and remote second for push and pull.');

local.plugins[0].metadata_signature=remote.plugins[0].metadata_signature='same-size-and-mtime';
context.components('plugins');assert.match(controls.plugins.innerHTML,/Downgrade/);
assert(!controls.plugins.innerHTML.includes('Source hash'));
console.log('PASS Metadata matches do not require equal version labels or expose content-hash controls.');

// Local destination Git must be visible even when the remote source has no Git metadata.
for(const kind of ['plugins','themes']){
 const id=local[kind][0].id;local[kind][0].git=true;pull=true;context.components(kind);
 let row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${id}"`));
 assert.match(row,/Git-protected · skipped/);assert.doesNotMatch(row,/Git repository on the destination|Skipped by default/);assert.match(row,/data-protected="true"[^>]* disabled/);assert.match(row,/data-include-git=/);
 remote[kind].find(item=>item.id===id).include_git=true;context.components(kind);
 row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${id}"`));
 assert.match(row,/data-protected="false"/);assert.match(row,/Git review required/);assert(!row.includes('data-include-git='));
 delete remote[kind].find(item=>item.id===id).include_git;delete local[kind][0].git;
}
pull=true;remote.plugins[0].git=true;context.components('plugins');assert.doesNotMatch(controls.plugins.innerHTML,/Git repository on the source/);assert.match(controls.plugins.innerHTML,/Git-protected · skipped/);assert.match(controls.plugins.innerHTML,/Include Git files/);
pull=false;context.components('plugins');assert.doesNotMatch(controls.plugins.innerHTML,/Git repository on the destination/);assert.match(controls.plugins.innerHTML,/Git-protected · skipped/);assert.match(controls.plugins.innerHTML,/Include Git files/);
remote.plugins[0].git=false;local.plugins[0].git=true;context.components('plugins');assert(!controls.plugins.innerHTML.includes('Git-protected'));
local.plugins[0].git=false;
remote.plugins[0].include_git=true;restoreContext.source=()=>remote;rebuilt=[];restoreContext.restoreSelection({plugins:[],themes:[],tables:[],media:'none'},false);assert.equal(remote.plugins[0].include_git,undefined);assert(rebuilt.includes('plugins'));
console.log('PASS Git destination protection on push/pull, Git source protection on pull, explicit unlock, and approval reset for saved settings.');

// Explicit Git selection approval must be confirmed, preserve other choices and respect busy/session guards.
const gitItem={id:'git',name:'Development plugin'},gitInput={value:'git',dataset:{protected:'true'},checked:false,focus(){this.focused=true;}},otherInput={value:'ordinary',dataset:{},checked:true};
let gitClick,gitConfirm=false;
const gitControls={workspace:{addEventListener(type,fn){gitClick=fn;}},recent:{value:'saved'}};
const gitContext={busy:false,session:null,$:id=>gitControls[id],source:()=>({plugins:[gitItem]}),confirm:()=>gitConfirm,document:{querySelectorAll:()=>[gitInput,otherInput]},components(){gitInput.dataset.protected='false';},lockSelection(){},updateSelection(){}};
vm.createContext(gitContext);
const gitStart=code.indexOf("    $('workspace').addEventListener('click', event => {\n        const button=event.target.closest('[data-include-git]');");
const gitEnd=code.indexOf("    $('workspace').addEventListener('click', event => {\n        const button=event.target.closest('[data-follow-links]');",gitStart);
vm.runInContext(code.slice(gitStart,gitEnd),gitContext);
const gitEvent={target:{closest:()=>({dataset:{gitKind:'plugins',includeGit:'git'}})},preventDefault(){},stopPropagation(){}};
gitClick(gitEvent);assert.equal(gitItem.include_git,undefined);assert(!gitInput.checked);
gitConfirm=true;gitClick(gitEvent);assert.equal(gitItem.include_git,true);assert(gitInput.checked&&otherInput.checked&&gitInput.focused);assert.equal(gitControls.recent.value,'');
delete gitItem.include_git;gitContext.busy=true;gitClick(gitEvent);assert.equal(gitItem.include_git,undefined);
gitContext.busy=false;gitContext.session={id:'retained'};gitClick(gitEvent);assert.equal(gitItem.include_git,undefined);
console.log('PASS Git opt-in confirmation, retained selection, keyboard focus and busy/retained-transfer guards.');

pull=true;local.plugins[0].git=true;context.session={selection:{git_overrides:['plugins/'+local.plugins[0].id]}};context.components('plugins');assert.match(controls.plugins.innerHTML,/Git included/);assert.match(controls.plugins.innerHTML,/Inclusion approved for this transfer/);assert(!controls.plugins.innerHTML.includes('data-include-git='));context.session=null;local.plugins[0].git=false;
console.log('PASS Reloaded retained transfers display their server-approved Git inclusion.');

for(const kind of ['plugins','themes']){
 context.components(kind);const previous=controls[kind].querySelector();previous.scrollTop=650;previous.scrollLeft=125;
 context.components(kind);const next=controls[kind].querySelector();assert.notEqual(next,previous);assert.equal(next.scrollTop,650);assert.equal(next.scrollLeft,125);
}
console.log('PASS Plugin/theme rebuilds preserve vertical and horizontal scroll across replaced containers.');

// Downgrade selection metadata is independent of file-match presentation and direction.
for(const kind of ['plugins','themes']){
 const a=local[kind][0],b=remote[kind].find(item=>item.id===a.id);
 b.version_order=-1;a.version_order=1;b.version='1.0';a.version='2.0';
 b.metadata_signature=a.metadata_signature='equal-metadata';
 pull=true;context.components(kind);
 let row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${b.id}"`));
 assert.match(row,/data-downgrade="true"/);assert.match(row,/Downgrade/);
 pull=false;context.components(kind);
 row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${a.id}"`));
 assert.match(row,/data-downgrade="false"/);
 a.version='1.0';a.version_order=-1;b.version='2.0';b.version_order=1;
 context.components(kind);row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${a.id}"`));assert.match(row,/data-downgrade="true"/);
 pull=true;context.components(kind);row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${b.id}"`));assert.match(row,/data-downgrade="false"/);
}
console.log('PASS Plugin/theme downgrade flags follow source/destination versions even when metadata matches.');

for(const kind of ['plugins','themes']){
 const a=local[kind][0],b=remote[kind].find(item=>item.id===a.id);
 a.version='1.0';b.version='1.0.0';a.version_order=b.version_order=0;a.metadata_signature='different-a';b.metadata_signature='different-b';
 for(const flow of [true,false]){pull=flow;context.components(kind);const row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${a.id}"`));assert.match(row,/data-version-match="true"/);assert.match(row,/Same version/);assert(!row.includes('Files differ'));}
 a.version=b.version='';a.version_order=b.version_order=null;context.components(kind);const unknown=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${a.id}"`));assert.match(unknown,/data-version-match="false"/);
}
console.log('PASS WordPress-equal versions match in push/pull despite different metadata; unknown versions are not matched.');

for(const isPull of [true,false])for(const kind of ['plugins','themes']){
 pull=isPull;const src=isPull?remote:local,entry=src[kind][0];
 entry.compatibility_error='Requires WordPress 7.2; destination runs 7.1.5.';
 context.components(kind);
 const row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${entry.id}"`));
 assert.match(row,/Incompatible · skipped/);assert.match(row,/Requires WordPress 7.2; destination runs 7.1.5/);assert.match(row,/data-protected="true"[^>]* disabled/);
 delete entry.compatibility_error;
}
console.log('PASS Incompatible components are visibly skipped and disabled in both transfer directions.');

for(const isPull of [true,false])for(const kind of ['plugins','themes']){
 pull=isPull;const src=isPull?remote:local,dst=isPull?local:remote,item=src[kind][0],target=dst[kind].find(row=>row.id===item.id);
 target.symlinks=true;target.symlink_root=true;target.git=true;
 context.components(kind);let row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${item.id}"`));
 assert.match(row,/data-protected="true"[^>]* disabled/);assert.match(row,/Destination contains symlinks/);assert.match(row,/data-overwrite-links=/);
 item.overwrite_symlinks=true;context.components(kind);row=controls[kind].innerHTML.split('class="csm-component csm-code-component"').find(row=>row.includes(`value="${item.id}"`));assert.match(row,/data-protected="false"/);assert.match(row,/development files will be overwritten/);
 delete item.overwrite_symlinks;target.symlinks=false;target.symlink_root=false;target.git=false;
}
console.log('PASS Destination links are skipped on push/pull until their own explicit overwrite approval, including Git-backed development targets.');
let overwriteClick,overwriteConfirm=false,overwritePrompt='';
const overwriteItem={id:'linked',name:'Development plugin'},overwriteInput={value:'linked',dataset:{protected:'true'},checked:false,focus(){this.focused=true;}},keptInput={value:'ordinary',dataset:{},checked:true};
const overwriteControls={workspace:{addEventListener(type,fn){overwriteClick=fn;}},recent:{value:'saved'}};
const overwriteContext={busy:false,session:null,$:id=>overwriteControls[id],source:()=>({plugins:[overwriteItem]}),destination:()=>({plugins:[{id:'linked',symlink_root:true}]}),confirm:message=>{overwritePrompt=message;return overwriteConfirm;},document:{querySelectorAll:()=>[overwriteInput,keptInput]},components(){overwriteInput.dataset.protected='false';},lockSelection(){},updateSelection(){}};
vm.createContext(overwriteContext);const overwriteStart=code.indexOf("    $('workspace').addEventListener('click', event => {\n        const button=event.target.closest('[data-overwrite-links]');");vm.runInContext(code.slice(overwriteStart,code.indexOf("    document.addEventListener('scroll'",overwriteStart)),overwriteContext);
const overwriteEvent={target:{closest:()=>({dataset:{overwriteKind:'plugins',overwriteLinks:'linked'}})},preventDefault(){},stopPropagation(){}};
overwriteClick(overwriteEvent);assert(!overwriteItem.overwrite_symlinks&&!overwriteInput.checked);assert.match(overwritePrompt,/uncommitted development changes/);assert.match(overwritePrompt,/shortcut stays in place/);
overwriteConfirm=true;overwriteClick(overwriteEvent);assert(overwriteItem.overwrite_symlinks&&overwriteInput.checked&&keptInput.checked&&overwriteInput.focused);
delete overwriteItem.overwrite_symlinks;overwriteContext.busy=true;overwriteClick(overwriteEvent);assert(!overwriteItem.overwrite_symlinks);overwriteContext.busy=false;overwriteContext.session={id:'retained'};overwriteClick(overwriteEvent);assert(!overwriteItem.overwrite_symlinks);
restoreContext.source=()=>({plugins:[overwriteItem],themes:[]});overwriteItem.overwrite_symlinks=true;restoreContext.restoreSelection({plugins:['linked','ordinary'],themes:[],tables:[],media:'none',overwrite_symlinks:['plugins/linked']},false);assert.equal(overwriteItem.overwrite_symlinks,undefined);
console.log('PASS Cancel/confirm, warning copy, selection preservation, focus, busy guards and fresh approval for reused settings.');
