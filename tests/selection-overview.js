/* Real overview rendering must agree with the transfer's included sections. */
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync(__dirname+'/../assets/admin.js','utf8'),controls={};
const $=id=>controls[id]??=({checked:false,value:'',hidden:true,dataset:{},querySelectorAll:()=>[]});
const items={tables:[{value:'large',checked:true}],plugins:[{value:'example',checked:true,dataset:{protected:'false'}}],themes:[],media_ids:[]};
const value={dataset:{incoming:'2.0',installed:'1.0'},textContent:'2.0'},status={dataset:{changeLabel:'Upgrade'}},old={hidden:false};
const row={dataset:{},querySelector:selector=>selector==='input[data-kind]'?items.plugins[0]:selector==='[data-incoming]'?value:selector==='[data-change-label]'?status:old};
$('plugins').querySelectorAll=()=>[row];$('enable-plugins').checked=true;$('enable-tables').checked=true;$('enable-media').checked=true;$('media-mode').value='all';
const context={$,inventoryLoading:false,inventoryError:'',presetLoading:false,sites:{replacements:{}},session:null,busy:false,cancelling:false,transferView:false,componentKinds:['tables','plugins','themes','media'],connectionState:{connections:[],recents:[]},source:()=>({tables:[{id:'large',bytes:300*1048576}]}),document:{querySelector:()=>null,querySelectorAll(selector){const kind=selector.match(/data-kind="([^"]+)"/)?.[1];return kind?(items[kind]||[]).filter(item=>!selector.includes(':checked')||item.checked):[];}},versionsMatch:()=>true,transferVersionMatches:()=>true,renderVersionStatus(){},syncMediaSelection(){},updateSetup(){},renderComponentSizes(){},filterComponents(){},lockReplacements(){},transferAction:()=> 'Pull',destinationAction:()=> 'Pull site'};
vm.createContext(context);vm.runInContext(code.slice(code.indexOf('    const bytes ='),code.indexOf('    const transferMeter'))+code.slice(code.indexOf('    function updateSelection('),code.indexOf('    function destinationAction(')),context);
context.updateSelection();assert.equal($('stage').disabled,false);assert.match($('tables-summary').textContent,/1 tables.*1 large/);assert.equal(row.dataset.included,'true');assert.equal(value.textContent,'2.0');assert.equal(old.hidden,false);
for(const kind of ['tables','plugins','media'])$('enable-'+kind).checked=false;
context.updateSelection();assert.equal($('stage').disabled,true,'Excluded child choices cannot enable an empty transfer');assert.equal($('tables-summary').textContent,'Not included');assert.equal($('plugins-summary').textContent,'Not included');assert.match($('selection-summary').textContent,/0 tables · 0 plugins.*no media/);assert.equal(row.dataset.included,'false');assert.equal(value.textContent,'2.0');assert.equal(old.hidden,false);assert.equal(status.textContent,'Upgrade');assert(items.plugins[0].checked,'Removing section preserves the child choice');
$('enable-plugins').checked=true;context.updateSelection();assert.equal($('stage').disabled,false);assert.equal(value.textContent,'2.0');assert.equal(row.dataset.included,'true');
console.log('PASS Overview, destination cells and transfer availability respect inclusion while preserving child choices.');

// Comparisons remain available before choosing a row; inclusion still controls execution.
items.plugins[0].checked=false;context.updateSelection();
assert.equal(row.dataset.included,'false');assert.equal(value.textContent,'2.0');assert.equal(old.hidden,false);assert.equal(status.textContent,'Upgrade');assert($('stage').disabled);
for(const label of ['Upgrade','Downgrade','New install','Files differ','Same version','Git-protected · skipped']){
 status.dataset.changeLabel=label;context.updateSelection();assert.equal(status.textContent,label);
}
status.dataset.changeLabel='Same version';$('plugins-force').checked=true;context.updateSelection();assert.equal(status.textContent,'Same version');
items.plugins[0].checked=true;context.updateSelection();assert.equal(status.textContent,'Same version · forced');
const css=fs.readFileSync(__dirname+'/../assets/clarity.css','utf8');
for(const change of ['upgrade','downgrade','install','different']){
 const rules=css.split('}').filter(rule=>rule.includes(`[data-change=${change}]`)&&rule.includes('.csm-destination-version'));
 assert(rules.length>0);assert(rules.every(rule=>!rule.includes('[data-included=')),'Comparison tone cannot depend on inclusion: '+change);
}
console.log('PASS Unchecked comparisons retain incoming versions, change labels and color rules; forced labels require inclusion.');

$('enable-tables').checked=false;context.updateSelection();assert($('ignore-active-plugins').disabled,'No database means activation choice is disabled');
$('enable-tables').checked=true;context.updateSelection();assert(!$('ignore-active-plugins').disabled,'Including database tables enables the activation choice');
context.busy=true;context.updateSelection();assert($('ignore-active-plugins').disabled,'Busy transfer locks the activation choice');
context.busy=false;context.session={id:'retained'};context.updateSelection();assert($('ignore-active-plugins').disabled,'Retained transfer locks its activation choice');

// Skipped downgrade counts are separate from selected outcomes and other skip reasons.
context.session=null;context.busy=false;
for(const kind of ['plugins','themes']){
 $('enable-'+kind).checked=true;
 const older={value:'old-summary-'+kind,checked:false,dataset:{downgrade:'true',protected:'false'}};
 const change={dataset:{changeLabel:'Downgrade'}};
 const olderRow={dataset:{},querySelector:selector=>selector==='input[data-kind]'?older:selector==='[data-change-label]'?change:null};
 const original=$(kind).querySelectorAll;$(kind).querySelectorAll=()=>[olderRow];
 context.updateSelection();assert.equal($(kind+'-summary').textContent,'1 downgrade skipped');
 const other={querySelector:selector=>selector==='input[data-kind]'?{checked:true,dataset:{}}:selector==='[data-change-label]'?{dataset:{changeLabel:'Version unverified'}}:null,dataset:{}};
 $(kind).querySelectorAll=()=>[olderRow,other];context.updateSelection();assert.equal($(kind+'-summary').textContent,'1 downgrade skipped · 1 unverified');
 $(kind).querySelectorAll=()=>[olderRow];
 older.checked=true;context.updateSelection();assert.equal($(kind+'-summary').textContent,'1 downgrade');
 older.checked=false;$(kind).querySelectorAll=()=>[olderRow,olderRow];context.updateSelection();assert.equal($(kind+'-summary').textContent,'2 downgrades skipped');
 older.dataset.downgrade='false';older.dataset.versionMatch='true';change.dataset.changeLabel='Same version';context.updateSelection();assert.equal($(kind+'-summary').textContent,'2 version matches skipped');
 older.dataset.protected='true';context.updateSelection();assert.equal($(kind+'-summary').textContent,'Empty selection','Protected rows are not counted as skipped downgrades');
 $('enable-'+kind).checked=false;context.updateSelection();assert.equal($(kind+'-summary').textContent,'Not included');
 $(kind).querySelectorAll=original;
}
console.log('PASS Plugin/theme summaries distinguish skipped downgrades, selected downgrades, plural counts, protected rows and disabled sections.');

// Bulk selection skips downgrades and remains toggleable after selecting all eligible rows.
context.session=null;context.busy=false;
const headers={};
for(const kind of ['plugins','themes']){
 $('enable-'+kind).checked=true;
 items[kind].push({value:'eligible-'+kind,checked:false,dataset:{protected:'false'}},{value:'older-'+kind,checked:false,dataset:{protected:'false',downgrade:'true'}},{value:'same-'+kind,checked:false,dataset:{protected:'false',versionMatch:'true'}});
 headers[kind]={checked:false,dataset:{selectKind:kind},matches:selector=>selector==='.csm-select-all'};
}
context.document.querySelector=selector=>headers[selector.match(/data-select-kind="([^"]+)"/)?.[1]]||null;
context.startComparisons=()=>{};
let onBulk;
$('workspace').addEventListener=(event,fn)=>onBulk=fn;
vm.runInContext(code.slice(code.indexOf("    $('workspace').addEventListener('change', event => {"),code.indexOf("    document.querySelectorAll('.csm-panel-disclosure')")),context);
for(const kind of ['plugins','themes']){
 const header=headers[kind],downgrade=items[kind].find(input=>input.dataset.downgrade==='true'),eligible=items[kind].filter(input=>input!==downgrade&&input.dataset.versionMatch!=='true');
 for(const input of items[kind])input.checked=false;
 header.checked=true;onBulk({target:header});
 assert(eligible.every(input=>input.checked));assert(!downgrade.checked);assert(!items[kind].find(input=>input.dataset.versionMatch==='true').checked);
 assert(header.checked&&!header.indeterminate,'Bulk checkbox must remain toggleable when downgrades are excluded');
 header.checked=false;onBulk({target:header});assert(items[kind].every(input=>!input.checked));
 downgrade.checked=true;header.checked=true;onBulk({target:header});assert(downgrade.checked,'Bulk selection preserves an individual downgrade opt-in');
 header.checked=false;onBulk({target:header});assert(!downgrade.checked,'Bulk deselection also clears individual opt-ins');
 context.session={id:'retained'};context.updateSelection();assert(header.disabled);context.session=null;
}
console.log('PASS Bulk plugin/theme selection skips downgrades, toggles off correctly, preserves explicit opt-ins and locks retained transfers.');

// A selected child cannot implicitly opt into downgrading its parent.
let onTheme;
$('themes').addEventListener=(event,fn)=>onTheme=fn;
context.source=()=>({themes:[{id:'child',parent:'parent'}]});
const parent={value:'parent',checked:false,dataset:{protected:'false',downgrade:'true'}};
context.document.querySelectorAll=()=>[parent];
vm.runInContext(code.slice(code.indexOf("    $('themes').addEventListener('change', event => {"),code.indexOf("    $('workspace').addEventListener('click', event => {\n        const button=event.target.closest('[data-include-git]');")),context);
onTheme({target:{value:'child',checked:true}});assert(!parent.checked);
parent.dataset.downgrade='false';parent.dataset.versionMatch='true';onTheme({target:{value:'child',checked:true}});assert(!parent.checked,'Matching parent remains unchecked');parent.dataset.versionMatch='false';onTheme({target:{value:'child',checked:true}});assert(parent.checked,'An ordinary required parent remains selected automatically');
console.log('PASS Child-theme selection requires individual opt-in for a downgraded parent.');
