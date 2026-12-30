// Only copy signed hidden fields. Other tabs may have unsaved user input.
export async function refresh(form, list, history, expectedCount) {
    const response = await fetch(location.href, {mode: 'same-origin', cache: 'no-store', redirect: 'error'});
    const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
    const next = fresh.querySelector('[data-review-form=mark] [name=review_version]');
    if (!response.ok || Number(next?.value) !== Number(form.elements.review_version.value) + 1 ||
        fresh.querySelectorAll('[data-anchor]').length !== expectedCount) {
        throw Error('Review changed');
    }
    for (const current of document.querySelectorAll('[data-review-form]')) {
        const updated = fresh.querySelector('[data-review-form="' + current.dataset.reviewForm + '"]');
        for (const input of updated.querySelectorAll('input[type=hidden]')) {
            const field = current.elements.namedItem(input.name);
            if (field?.type === 'hidden') field.value = input.value;
        }
    }
    const updatedList = fresh.querySelector('.note-list');
    for (const field of list.querySelectorAll('.reply textarea')) {
        if (!field.value) continue;
        const card = updatedList.querySelector('#' + field.closest('.note-card').id);
        if (card?.querySelector('.reply')) {
            card.querySelector('textarea').value = field.value;
            card.querySelector('.reply').open = true;
        }
    }
    list.dataset.nextNumber = updatedList.dataset.nextNumber;
    list.replaceChildren(...updatedList.children);
    history.replaceChildren(...fresh.querySelector('.review-history').children);
}
