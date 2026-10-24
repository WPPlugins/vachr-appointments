(() => {
  'use strict';

  function render(root = document) {
    if (typeof QRCode === 'undefined') return;

    root.querySelectorAll('[data-vachr-appointment-payment-qr]').forEach((element) => {
      if (element.dataset.vachrAppointmentPaymentQrRendered === '1') return;

      const target = element.querySelector('.vachr-appointment-payment-qr-code');
      const payload = element.dataset.vapPaymentQr || '';
      if (!target || !payload) return;

      target.textContent = '';
      new QRCode(target, {
        text: payload,
        width: 180,
        height: 180,
        correctLevel: QRCode.CorrectLevel.M
      });
      element.dataset.vapPaymentQrRendered = '1';
    });
  }

  window.VAPPaymentQR = { render };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => render());
  } else {
    render();
  }
})();
