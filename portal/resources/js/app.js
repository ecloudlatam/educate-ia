import '../css/voice-stage.css';
if (document.querySelector('#oral')) {
    import('./oral.js').then(({ mountExam }) => mountExam());
}

if (document.querySelector('#rehearsal')) {
    import('./rehearsal.js').then(({ mountRehearsal }) => mountRehearsal());
}
