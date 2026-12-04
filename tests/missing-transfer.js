const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(__dirname+'/../assets/admin.js','utf8');
const controls={};const messages=[];let mode='missing';
const c={session:{id:'fixture',direction:'push'},summary:null,sites:null,cancelling:false,cancellation:0,activeRequests:new Set(),transferView:true,
 $:id=>controls[id]||(controls[id]={hidden:true}),message:t=>messages.push(t),currentSelection(){},renderPreview(){},updateSelection(){},
 api:async op=>{if(op==='status'||mode==='failure'&&op==='recover')throw Error('Transfer not found.');if(op==='recover')return {status:'cancelled',notice:'Local session cleared; destination recovery was not verified.'};return {};},
 transferMeter:{finish(s){assert.equal(s,'cancelled');}},finishTransfer(){throw Error('Cannot claim restoration');},fail(){},Date,Promise,setTimeout};
vm.createContext(c);
const start=source.indexOf('    async function load('),end=source.indexOf('        const generation=++inventoryGeneration',start);
vm.runInContext(source.slice(start,end)+'    }',c);
vm.runInContext(source.slice(source.indexOf('    async function cancelTransfer()'),source.indexOf("    $('discard').addEventListener('click', cancelTransfer)")),c);
(async()=>{
 await assert.rejects(c.load(),/Transfer not found/);assert.equal(controls.discard.hidden,false,'Status failure must leave Cancel visible');assert.equal(controls.workspace.hidden,false);
 c.load=async()=>{};await c.cancelTransfer();assert.equal(c.session,null);assert.equal(controls.error.hidden,true);assert(messages.at(-1).includes('not verified'));assert(!messages.at(-1).includes('Destination unchanged'));
 c.session={id:'fixture'};mode='failure';await c.cancelTransfer();assert(c.session);assert.equal(c.cancelling,false);assert.equal(controls.discard.disabled,false);assert(messages.at(-1).includes('Try Cancel transfer again'));
 console.log('PASS Missing status retains Cancel, confirmed orphan cleanup clears session without claiming recovery, failed cancellation remains retryable');
})().catch(e=>{console.error(e);process.exitCode=1;});
