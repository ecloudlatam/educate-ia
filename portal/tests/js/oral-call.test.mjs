import { test } from 'node:test';
import assert from 'node:assert/strict';
import { oralCall } from '../../resources/js/oral-call.js';

test('Una llamada. Confirma la primera, espera 60 s en la segunda y cierra al final',async t=>{
    let options, connections=0, ends=0, last, completed=false;
    const reasons=[], commands=[];
    const tick = () => new Promise(resolve=>setImmediate(resolve));
    t.mock.timers.enable({apis:['setInterval','setTimeout','Date'],now:1});
    t.mock.method(performance,'now',()=>Date.now());
    const item=i=>i===3?{finished:true}:{position:i,question:'Tema '+(i+1)};
    const session={getId:()=>'call',setMicMuted(){},sendUserMessage:s=>commands.push(s),endSession:async()=>{ends++}};
    const call=oralCall({
        connect:async opts=>{options=opts;connections++;return session},
        stage:{set(){},time(n){last=n}},describe(){},message(){},
        start:async turn=>({...turn,deadline:60,serverTime:0}),
        advance:async(turn,reason)=>{reasons.push(reason);return item(turn.position+1)},
        finish:()=>{completed=true},fail:error=>assert.fail(error),
    });
    const speak=async()=>{options.onModeChange({mode:'speaking'});options.onModeChange({mode:'listening'});await tick()};
    await call.open(item(0),{signed_url:'wss://test',binding:'demo'});
    await speak();
    t.mock.timers.tick(5000);
    await speak(); // La intervención del agente no reinicia el minuto.
    assert.equal(last,55);
    const confirm=numero=>options.clientTools.confirmar_respuesta({numero});
    assert.match(await confirm(1),/Pregunta 2/);
    await speak();
    await confirm(1);
    t.mock.timers.tick(59000);
    assert.equal(last,1);
    t.mock.timers.tick(1000);
    await tick();
    assert.match(commands[0],/Pregunta 3/);
    await speak();
    await confirm(3);
    assert.deepEqual(reasons,['confirmed','timeout','confirmed']);
    assert.equal(connections,1);
    assert.equal(ends,1);
    assert.ok(completed);
});
