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
for(const label of ['Upgrade','Downgrade','New install','Files differ','Size and timestamps match','Git-protected · skipped']){
 status.dataset.changeLabel=label;context.updateSelection();assert.equal(status.textContent,label);
}
status.dataset.changeLabel='Size and timestamps match';$('plugins-force').checked=true;context.updateSelection();assert.equal(status.textContent,'Size and timestamps match');
items.plugins[0].checked=true;context.updateSelection();assert.equal(status.textContent,'Matching · forced');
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
