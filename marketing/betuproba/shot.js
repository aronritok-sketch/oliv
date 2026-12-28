const {chromium}=require('playwright');(async()=>{const b=await chromium.launch();const p=await b.newPage({viewport:{width:1450,height:900},deviceScaleFactor:1});
await p.goto('file://'+process.argv[2],{waitUntil:'networkidle'});await p.evaluate(()=>document.fonts.ready);await p.waitForTimeout(800);
const r=await p.evaluate(async()=>{const fams=['Fraunces','Gloock','Young Serif','Instrument Serif','Playfair Display','Quicksand','Montserrat','Domine','Inter Tight'];return fams.map(f=>f+': '+document.fonts.check('40px "'+f+'"','ő ű Ő Ű ā ś'))});console.log(r.join('\n'));
await p.screenshot({path:process.argv[3],fullPage:true});await b.close();})();
