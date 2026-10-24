document.addEventListener('click', function (event) {
	if (event.target.closest('.vachr-appointment-print')) {
		window.print();
	}
});
