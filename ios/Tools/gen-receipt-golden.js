// Regenerate encoder golden vectors from the real ePOS SDK's pure functions.
// Usage: node ios/Tools/gen-receipt-golden.js   (run from repo root)
const fs = require('fs');
const s = fs.readFileSync('public/assets/js/epos-2.24.0.js', 'utf8');
const src = (n) => { let i = s.indexOf('function ' + n + '('); let b = s.indexOf('{', i), d = 0, k = b;
  for (; k < s.length; k++) { if (s[k] === '{') d++; else if (s[k] === '}') { d--; if (d === 0) { k++; break; } } }
  return s.slice(i, k); };
eval(src('toMonoImage')); eval(src('toBase64Binary'));
const img = (w, h, fn) => { const data = new Uint8ClampedArray(w*h*4);
  for (let y=0;y<h;y++) for (let x=0;x<w;x++){ const c=fn(x,y); const p=(y*w+x)*4;
    data[p]=c[0]; data[p+1]=c[1]; data[p+2]=c[2]; data[p+3]=255; } return {data,width:w,height:h}; };
const bytes = (im) => Array.from(toMonoImage(im, 0, 1)).map(c => c.charCodeAt(0));
console.log('8x2 blackWhite:', bytes(img(8,2,(x,y)=>y===0?[0,0,0]:[255,255,255])));          // [255,0]
console.log('8x1 gradient:  ', bytes(img(8,1,x=>{const v=x*32;return [v,v,v];})));             // [208]
console.log('5x1 allBlack:  ', bytes(img(5,1,()=>[0,0,0])));                                   // [248]
console.log('8x1 x3only:    ', bytes(img(8,1,x=>x===3?[0,0,0]:[255,255,255])));                // [32]
