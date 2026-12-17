if (document.querySelector('#oral')) {
    import('./oral.js').then(({ mountExam }) => mountExam());
}
