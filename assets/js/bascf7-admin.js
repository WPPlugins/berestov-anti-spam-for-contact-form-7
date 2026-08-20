(function(){
	var button = document.getElementById('bascf7-donate-toggle');
	var wallet = document.getElementById('bascf7-donate-wallet');
	if (!button || !wallet) {
		return;
	}
	button.onclick = function() {
		var expanded = 'true' === button.getAttribute('aria-expanded');
		button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
		wallet.style.display = expanded ? 'none' : 'block';
	};
}());
