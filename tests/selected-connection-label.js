const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../assets/admin.js'),'utf8');
const input={value:'',focus(){this.focused=true;},select(){this.selected=true;},setCustomValidity(value){this.validation=value;},reportValidity(){this.reported=true;}};
const button={focus(){this.focused=true;}},toggle={innerHTML:'',querySelector(selector){return selector==='input'?input:button;}},menu={open:true},calls=[];
let pending;
const context={busy:false,session:null,connectionState:{selected:'a',connections:[{id:'a',name:'Production'}]},$:id=>id==='site-menu'?menu:toggle,esc:value=>value,renderEndpoints(){calls.push('render');},feedback(){},run:fn=>{pending=fn();},api:async(op,data)=>calls.push([op,data])};
vm.createContext(context);
const start=source.indexOf('    function editSelectedConnectionLabel(');
vm.runInContext(source.slice(start,source.indexOf("    $('site-menu-toggle').addEventListener('click'",start)),context);
(async()=>{
    context.editSelectedConnectionLabel('edit');assert.equal(menu.open,false);assert.match(toggle.innerHTML,/value="Production"/);assert(input.focused&&input.selected);
    input.value='  ';context.editSelectedConnectionLabel('save');assert(input.reported);assert.equal(calls.length,0);
    input.value='  Staging  ';context.editSelectedConnectionLabel('save');await pending;assert.equal(calls[0][0],'rename_connection');assert.equal(calls[0][1].site,'a');assert.equal(calls[0][1].name,'Staging');assert(button.focused);
    const count=calls.length;context.editSelectedConnectionLabel('cancel');assert.equal(calls.length,count+1);
    context.session={id:'retained'};toggle.innerHTML='unchanged';context.editSelectedConnectionLabel('edit');assert.equal(toggle.innerHTML,'unchanged');
    console.log('PASS Selected-label inline editing, focus, blank validation, trimmed save, cancel and retained-transfer guard.');
})().catch(error=>{console.error(error);process.exitCode=1;});
