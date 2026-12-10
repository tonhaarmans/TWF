const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path');
const {JSDOM}=require('jsdom');
const dom=new JSDOM('<div id="publishCard"></div>',{runScripts:'outside-only',url:'http://localhost/'});
const w=dom.window;
const settings={protocol:'sftp',host:'example.test',port:'22',username:'fixture',publicPath:'/site',privatePath:'',deploymentRoot:'',keyPath:''};
w.state={selected:{id:'a',publishCurrent:true}};
let poll,verified=true,review={id:'r',status:'reviewed',counts:{add:1,replace:0,unchanged:1},rows:[],createdAt:new Date().toISOString(),host:'example.test',publicPath:'/site',backupFiles:0};
w.setInterval=fn=>{poll=fn;return 0;};
w.fetch=async (url,options)=>{
 const req=options?.body?JSON.parse(options.body):{};
 let value;
 if(req.action==='session-read')value={ok:true,password:'fixture',verified};
 else if(req.action==='test'){verified=true;value={ok:true};}
 else value={ok:true,settings,transfer:{status:'success',operation:'test',jobId:'t'},review,recoveries:[]};
 return {ok:true,text:async()=>JSON.stringify(value)};
};
function load(name){w.eval(fs.readFileSync(path.join(__dirname,'../payload/gui-web',name),'utf8'));}
const tick=()=>new Promise(r=>setTimeout(r,20));
(async()=>{
 try{
 load('transfer.js');load('recovery.js');await tick();await poll();
 const ctx=()=>w.TlfTransfer.context(),apply=w.document.getElementById('publishApply');
 assert.equal(ctx().connectionVerified,true);assert.equal(apply.disabled,false);
 w.TlfTransfer.disconnect();assert.equal(ctx().connectionVerified,false);assert.equal(apply.disabled,true);
 await w.TlfTransfer.run('test');assert.equal(ctx().connectionVerified,true);assert.equal(apply.disabled,false);
 w.state.selected={id:'b',publishCurrent:true};assert.equal(ctx().connectionVerified,false);assert.equal(ctx().locked,true);
 verified=false;review=null;await poll();assert.equal(ctx().connectionVerified,false);assert.equal(apply.disabled,true);
 assert.equal(w.document.getElementById('publishReview').hidden,true);
 console.log('PASS: verified hosting, immediate disconnect, reconnect, project isolation, stale review removal');
 }finally{w.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
