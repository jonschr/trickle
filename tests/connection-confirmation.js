// Run the actual paste/save handlers without a WordPress or remote connection.
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(require('node:path').join(__dirname,'../assets/admin.js'),'utf8');
const controls={},calls=[];
for(const id of ['remote-code','remote-name','connection-url','connect-status','connection-dialog','auth-remove','auth-username','auth-password','connect-site'])controls[id]={value:'',dataset:{},listeners:{},addEventListener(type,fn){this.listeners[type]=fn;},focus(){this.focused=true;}};
controls['connection-dialog'].open=true;controls['connection-dialog'].close=function(){this.open=false;};
let pending;
const context={$:id=>controls[id],busy:false,session:null,connectionState:{connections:[{id:'saved',url:'https://remote.test'}]},atob:value=>Buffer.from(value,'base64').toString(),
    run:fn=>{pending=fn();},api:async(op,data)=>{calls.push([op,data]);return {state:{}};},renderConnections(){},clearInventory(){},startInventoryLoad(){},feedback(){}};
vm.createContext(context);
vm.runInContext(source.slice(source.indexOf('    function connectionCodeUrl('),source.indexOf("    $('check-remote-update')",source.indexOf('    function connectionCodeUrl('))),context);
const code=url=>url+'\n'+'a'.repeat(64);
(async()=>{
    controls['remote-code'].value=code('https://remote.test');controls['remote-code'].listeners.input();
    assert.equal(calls.length,0,'Paste must not connect or save');assert.equal(controls['connection-url'].value,'https://remote.test');
    controls['connect-site'].listeners.click();assert.equal(calls.length,0);assert(controls['remote-name'].focused);
    controls['remote-name'].value='  Production  ';controls['connect-site'].listeners.click();await pending;
    assert.equal(calls.length,1);assert.equal(calls[0][1].name,'Production');assert.equal(controls['connection-dialog'].open,false);
    controls['connection-dialog'].open=true;controls['connection-dialog'].dataset.site='saved';controls['remote-name'].value='Updated';
    controls['remote-code'].value=code('https://different.test');controls['connect-site'].listeners.click();assert.equal(calls.length,1);assert.match(controls['connect-status'].textContent,/different URL/);
    controls['remote-code'].value=code('https://remote.test/');controls['connect-site'].listeners.click();await pending;assert.equal(calls[1][1].site,'saved');
    controls['connection-dialog'].open=true;controls['remote-code'].value=Buffer.from(JSON.stringify({url:'https://remote.test',key:'a'.repeat(64)})).toString('base64');
    controls['remote-code'].listeners.input();assert.equal(controls['connection-url'].value,'https://remote.test');assert.equal(calls.length,2);
    controls['remote-code'].value='partial';controls['remote-code'].listeners.input();assert.equal(controls['connection-url'].value,'');
    controls['connect-site'].listeners.click();assert.equal(calls.length,2);
    controls['remote-code'].value=code('https://remote.test');context.session={id:'retained'};controls['connect-site'].listeners.click();assert.equal(calls.length,2);
    console.log('PASS Paste stays local, URL preview, required label, explicit save, immutable update URL, legacy code and retained-transfer guard.');
})().catch(error=>{console.error(error);process.exitCode=1;});
