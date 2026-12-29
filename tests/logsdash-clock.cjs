const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

let now = 2000000;
const events = [];
const handlers = {};
const tasks = [];
const storage = new Map();
const addEventListener = (name, fn) => (handlers[name] ??= []).push(fn);
const emit = name => handlers[name].forEach(fn => fn({}));
const document = {hidden:false, addEventListener, querySelector:()=>null};
const context = {
  document, window:{addEventListener}, navigator:{}, location:{pathname:'/blog',search:''},
  localStorage:{}, sessionStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)},
  URLSearchParams, Date:class extends Date {static now(){return now;}},
  setInterval:fn=>tasks.push(fn),
  fetch:async (url, opts) => {
    if (opts.body) events.push(JSON.parse(opts.body));
    return {json:async()=>({})};
  }
};
vm.runInNewContext(fs.readFileSync(__dirname+'/../public/js/analytics.js','utf8'),context);
const tick = seconds => {now+=seconds*1000; tasks.forEach(fn=>fn());};
const seconds = () => events.filter(e=>e.event_type==='time_on_page').reduce((n,e)=>n+e.event_data.seconds,0);
tick(15);
now+=5000;
document.hidden=true;
emit('visibilitychange');
tick(2000);
assert.equal(seconds(),20);
document.hidden=false;
emit('visibilitychange');
const views=events.filter(e=>e.event_type==='page_view');
assert.equal(views.length,2);
assert.notEqual(views[0].session_token,views[1].session_token);
tick(200);
assert.equal(seconds(),110);
emit('keydown');
tick(5);
emit('pagehide');
emit('pagehide');
assert.equal(seconds(),115);
assert.equal(events.filter(e=>e.event_type==='session_end').length,1);
console.log('LogsDash clock OK');
