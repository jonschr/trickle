/* Exercise actual dialog lifecycle and focus helpers; no transfer or network. */
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm');
const source=fs.readFileSync(__dirname+'/../assets/admin.js','utf8'),nodes={},classes=new Set();
const document={activeElement:null,body:{classList:{add:n=>classes.add(n),remove:n=>classes.delete(n)}}};
function node(id){return nodes[id]??=( {id,hidden:true,children:[],focus(){document.activeElement=this;},append(...items){for(const item of items)item.parentElement=this;this.children.push(...items);},prepend(item){item.parentElement=this;this.children.unshift(item);},insertBefore(item){item.parentElement=this;},getClientRects(){return this.hidden?[]:[{}];},closest(){return this.hidden?{}:null;}} );}
const dialog=node('transfer-dialog');dialog.open=false;dialog.showModal=function(){this.open=true;};dialog.close=function(){this.open=false;};
const actionHome=node('action-home');
const c={transferMeter:{clear(){}},$:node,transferView:false,session:null,busy:false,cancelling:false,migrateVisible:true,actionHome,document,updateSelection(){c.syncTransferDialog();}};
c.renderSkippedFolders=()=>{};
vm.createContext(c);vm.runInContext(source.slice(source.indexOf('    function syncTransferDialog('),source.indexOf('    function filterComponents(')),c);
c.syncTransferDialog();assert(!dialog.open);
c.session={id:'retained'};c.transferView=true;c.syncTransferDialog();assert(dialog.open);assert(classes.has('csm-transfer-open'));assert.equal(node('error').parentElement,node('transfer-notices'));assert.equal(node('stage').parentElement,node('transfer-controls'));assert.equal(document.activeElement,node('action-title'));assert(!node('close-transfer').hidden);
c.migrateVisible=false;document.activeElement=node('settings');c.syncTransferDialog();assert(!dialog.open,'Settings remains accessible while a job is retained');assert.equal(document.activeElement,node('settings'),'Hidden transfer does not steal settings focus');
c.migrateVisible=true;c.syncTransferDialog();assert(dialog.open,'Returning to Migrate restores the retained transfer dialog');
const retained=c.session;c.closeTransferView();assert(!dialog.open,'Retained transfer window can be dismissed');assert.equal(c.session,retained,'Dismissal retains recovery state');assert(!node('retained-note').hidden);assert.equal(document.activeElement,node('resume-transfer'));c.syncTransferDialog();assert(!dialog.open,'Background refresh cannot reopen a dismissed window');c.transferView=true;c.syncTransferDialog();assert(dialog.open,'View transfer reopens retained progress');
c.session=null;c.busy=true;c.transferView=true;c.closeTransferView();assert(!dialog.open,'Initial preparation can be hidden without stopping work');
c.busy=false;node('completion').hidden=false;c.syncTransferDialog();assert(!node('close-transfer').hidden);
c.closeTransferView();assert(!dialog.open);assert(!classes.has('csm-transfer-open'));assert.equal(node('stage').parentElement,actionHome);assert.equal(node('error').parentElement,node('app-notices'));assert(node('completion').hidden&&node('transfer-meter').hidden);
assert.equal(document.activeElement,node('stage'),'Dismissal restores focus to the setup action');
const first=node('first'),last=node('last');first.hidden=last.hidden=false;dialog.querySelectorAll=()=>[first,last];
let prevented=false;const key=shift=>({key:'Tab',shiftKey:shift,preventDefault(){prevented=true;}});
document.activeElement=last;c.containTransferFocus(key(false));assert(prevented&&document.activeElement===first);
prevented=false;document.activeElement=first;c.containTransferFocus(key(true));assert(prevented&&document.activeElement===last);
prevented=false;document.activeElement=node('action-title');c.containTransferFocus(key(true));assert(prevented&&document.activeElement===last);
c.transferAction=()=> 'Pull';c.destinationAction=()=> 'Pull into this site';c.bytes=String;c.message=c.renderActivity=c.renderPreview=c.updateSetup=()=>{};
vm.runInContext(source.slice(source.indexOf('    function showSummary('),source.indexOf('    async function finishTransfer(')),c);
for(const status of ['staging','applying','restoring','backup_copy']){c.session={};c.summary={status,tables:0,files:0,bytes:0};c.showSummary();assert(!node('discard').hidden,'Cancel remains available during '+status);}
console.log('Transfer dialog checks passed: retained sessions, safe dismissal while busy, notices, action restoration, completion and keyboard focus.');

// Automatic recovery retains the result dialog after clearing its session.
c.transferView=true;c.session=null;c.busy=true;c.transferMeter.phase='cancelled';
node('completion').hidden=true;node('discard').hidden=false;
c.syncTransferDialog();
assert(dialog.open);assert.equal(node('action-title').textContent,'Transfer cancelled');
for(const id of ['stage','apply','rollback','discard','activity'])assert(node(id).hidden,id+' hidden after cancellation');
assert(!node('close-transfer').hidden,'Close remains available during an in-flight request');
c.busy=false;c.cancelling=true;c.syncTransferDialog();c.closeTransferView();assert(!dialog.open,'Cancellation cleanup cannot trap the user in a modal');c.transferView=true;
c.cancelling=false;c.syncTransferDialog();assert(!node('close-transfer').hidden,'Cancelled result can be closed');
const markup=fs.readFileSync(__dirname+'/../includes/admin.php','utf8');
assert(markup.indexOf('id="csm-close-transfer"')>markup.indexOf('>View site</a></div>'),'Done is outside the hidden success completion group');
c.closeTransferView();assert(!dialog.open,'Done dismisses cancelled result');
console.log('PASS Cancelled dialog hides transfer actions, updates title and exposes Done independently of success controls.');

c.transferView=true;c.session=null;c.transferMeter.phase='failed';c.syncTransferDialog();
assert.equal(node('action-title').textContent,'Transfer failed');
for(const id of ['stage','apply','rollback','discard','activity'])assert(node(id).hidden);
console.log('PASS Failure cleanup keeps a failed result title with no stale transfer actions.');
