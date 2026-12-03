(() => {
  'use strict';

  // Generic repeater: [data-vap-repeater] holds the items, the following <template data-vap-repeater-template>
  // is the blueprint of a new item (index placeholder __INDEX__) and [data-vap-repeater-add] appends it.
  function init(container) {
    const template = container.parentElement.querySelector('[data-vap-repeater-template]');
    const add = container.parentElement.querySelector('[data-vap-repeater-add]');
    let next = parseInt(container.dataset.nextIndex || '0', 10) || container.children.length;
    if (add && template) {
      add.addEventListener('click', () => {
        const holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.split('__INDEX__').join(String(next++));
        while (holder.firstElementChild) container.appendChild(holder.firstElementChild);
      });
    }
    container.addEventListener('click', (event) => {
      const button = event.target.closest('[data-vap-repeater-remove]');
      if (!button) return;
      const item = button.closest('.vap-repeater__item');
      if (item) item.remove();
    });
  }

  document.querySelectorAll('[data-vap-repeater]').forEach(init);

  document.querySelectorAll('form').forEach((form) => {
    form.addEventListener('submit', (event) => {
      for (const row of form.querySelectorAll('[data-vap-deposit-rule]')) {
        const type = row.querySelector('select[name$="[type]"]');
        const currency = row.querySelector('select[name$="[currency]"]');
        const minimum = row.querySelector('input[name$="[minimum_price]"]');
        const amount = row.querySelector('input[name$="[value]"]');
        if (!type || !currency || !minimum || !amount) continue;
        currency.required = type.value === 'fixed' || Number(minimum.value) > 0;
        amount.required = type.value !== 'full';
        amount.min = type.value === 'full' ? '0' : '0.01';
        if (!currency.reportValidity() || !amount.reportValidity()) {
          event.preventDefault();
          break;
        }
      }
    });
  });
})();
