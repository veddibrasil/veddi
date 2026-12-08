// <label for> não alcança os elementos customizados do Flux: o texto ao lado precisa marcar a caixa.
document.addEventListener('click', (event) => {
    const label = event.target.closest('label[for]');
    const control = label && document.getElementById(label.htmlFor);

    if (!control?.matches('ui-checkbox, ui-switch') || event.target.closest('a, button, input, ui-checkbox, ui-switch')) {
        return;
    }

    event.preventDefault();
    control.click();
});
