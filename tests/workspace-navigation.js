/* Exercise real component-rail helpers without changing selected contents. */
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../assets/admin.js'),'utf8');
const kinds=['tables','plugins','themes','media'],controls={},panels=[];
for(const kind of kinds){controls[kind+'-body']={hidden:true};controls['enable-'+kind]={checked:false};controls['disclose-'+kind]={setAttribute(k,v){this[k]=v;},removeAttribute(k){delete this[k];}};panels.push({dataset:{componentPanel:kind},toggleAttribute(k,on){this[k]=on;}});}
controls['component-workbench']={dataset:{current:'tables'},querySelectorAll(){return panels;}};
for(const id of ['selection-placeholder','placeholder-title','include-current'])controls[id]={};
const items=[{value:'a',checked:false,dataset:{}},{value:'b',checked:false,dataset:{}}];
const context={componentKinds:kinds,$:id=>controls[id],document:{querySelectorAll(){return items;}},renderMedia(){}};
vm.createContext(context);vm.runInContext(source.slice(source.indexOf('    function setPanelOpen('),source.indexOf('    function resetComponents(')),context);
context.showComponent('tables');assert.equal(controls['selection-placeholder'].hidden,true);
context.setComponent('tables',true,true);assert.equal(controls['selection-placeholder'].hidden,true);assert(items.every(item=>item.checked));
context.showComponent('themes');assert.equal(controls['selection-placeholder'].hidden,true);assert.equal(controls['disclose-tables']['aria-expanded'],'true');assert.equal(controls['tables-body'].hidden,false,'Hidden panes retain expansion preference');assert(items.every(item=>item.checked),'Switching rail leaves selections intact');
context.showComponent('tables');assert.equal(controls['selection-placeholder'].hidden,true);assert.equal(controls['disclose-tables']['aria-current'],'true');
context.setPanelOpen('tables',false);assert(controls['enable-tables'].checked);assert(items.every(item=>item.checked));assert.equal(controls['include-current'].textContent,'Show selection');
context.setPanelOpen('tables',true);assert.equal(controls['selection-placeholder'].hidden,true);
context.setComponent('tables',false,true);assert(items.every(item=>!item.checked));assert.equal(controls['selection-placeholder'].hidden,true);
console.log('Accordion checks passed: inclusion, switching, collapse/reopen, ARIA state and selection preservation.');
// Bind the actual tab click handlers. A tab always opens; only inclusion changes its checkbox.
const buttons=kinds.map(kind=>Object.assign(controls['disclose-'+kind],{dataset:{disclose:kind},addEventListener(_,fn){this.click=fn;}}));
context.document.querySelectorAll=selector=>selector==='.csm-panel-disclosure'?buttons:items;
vm.runInContext(source.slice(source.indexOf("    document.querySelectorAll('.csm-panel-disclosure').forEach"),source.indexOf("    $('include-current').addEventListener")),context);
context.setComponent('themes',true,true);const selected=items.map(item=>item.checked);
controls['disclose-themes'].click();controls['disclose-themes'].click();
assert.equal(controls['themes-body'].hidden,false);assert.equal(controls['enable-themes'].checked,true);assert.deepEqual(items.map(item=>item.checked),selected);
context.setComponent('plugins',false,true);controls['disclose-plugins'].click();
assert.equal(controls['component-workbench'].dataset.current,'plugins');assert.equal(controls['plugins-body'].hidden,false);assert.equal(controls['enable-plugins'].checked,false);assert(items.every(item=>!item.checked));
console.log('PASS Disclosure clicks toggle checked or unchecked components without toggling inclusion or selected items.');

// Opening any section closes every other section without changing inclusion or item choices.
for(const kind of kinds)controls['enable-'+kind].checked=true;
for(const item of items)item.checked=true;
for(const kind of kinds){
 controls['disclose-'+kind].click();
 if(controls[kind+'-body'].hidden)controls['disclose-'+kind].click();
 for(const other of kinds){
  assert.equal(controls[other+'-body'].hidden,other!==kind);
  assert.equal(controls['disclose-'+other]['aria-expanded'],String(other===kind));
  assert(controls['enable-'+other].checked,'Collapsing must preserve inclusion');
 }
 assert(items.every(item=>item.checked),'Collapsing must preserve item choices');
}
controls['disclose-media'].click();assert(kinds.every(kind=>controls[kind+'-body'].hidden),'The last open section can be collapsed');
context.setPanelOpen('tables',true);context.setComponent('plugins',true);assert(controls['tables-body'].hidden);assert(!controls['plugins-body'].hidden);
console.log('PASS Exclusive section opening, collapse-all state, inclusion preservation, item preservation and component enabling.');
