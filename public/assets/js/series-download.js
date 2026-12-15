// « Tout télécharger » d'une série (vue Manga) : lance le téléchargement des tomes l'un après
// l'autre, un fichier par tome, sans charge particulière pour le serveur (chaque tome passe par la
// route /download habituelle). Un second clic pendant la file l'arrête.
(function () {
    'use strict';

    // Délai entre deux tomes : laisse le navigateur démarrer chaque téléchargement sans les bloquer.
    var DELAY_MS = 1500;
    var running = new WeakMap(); // bouton → fonction d'arrêt

    function start(button) {
        var urls;
        try { urls = JSON.parse(button.getAttribute('data-urls') || '[]'); } catch (e) { urls = []; }
        if (!urls.length || !window.confirm(button.getAttribute('data-confirm'))) {
            return;
        }

        var index = 0;
        var timer = null;

        function stop(text) {
            window.clearTimeout(timer);
            running.delete(button);
            button.textContent = text || button.getAttribute('data-label');
        }

        function next() {
            if (index >= urls.length) {
                stop(button.getAttribute('data-done') + ' · ' + urls.length + ' / ' + urls.length);
                return;
            }
            var a = document.createElement('a');
            a.href = urls[index];
            a.setAttribute('download', '');
            a.style.display = 'none';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            index++;
            button.textContent = button.getAttribute('data-stop') + ' · ' + index + ' / ' + urls.length;
            timer = window.setTimeout(next, DELAY_MS);
        }

        running.set(button, function () { stop(); });
        next();
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('.series-dl') : null;
        if (!button) {
            return;
        }
        // Le bouton est dans le <summary> : ne pas plier/déplier la série en cliquant dessus.
        event.preventDefault();
        var stop = running.get(button);
        if (stop) {
            stop();
        } else {
            start(button);
        }
    });
})();
