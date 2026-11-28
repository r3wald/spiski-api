// Zeigt den Teilen-Code aus der URL (/join/<code>) gut lesbar in Vierergruppen
// und kopiert ihn auf Knopfdruck in die Zwischenablage.
(function () {
  var code = decodeURIComponent(location.pathname.replace(/^\/join\/?/, '')).replace(/[^0-9A-Za-z]/g, '').toUpperCase();
  if (!code) {
    return;
  }
  document.getElementById('code').textContent = code.match(/.{1,4}/g).join('-');

  // Die Web-App tritt der Liste ueber denselben Pfad bei. Bei verschluesselten
  // Listen stehen Listenschluessel und Listen-ID im Fragment (#k=…&l=…,
  // CLAUDE.md 14): Es geht nie an den Server und muss deshalb hier an den
  // Verweis gehaengt werden.
  var key = /^#k=[A-Za-z0-9_-]+&l=[0-9a-fA-F-]{36}$/.test(location.hash) ? location.hash : '';
  document.getElementById('web').href = '/app/join/' + encodeURIComponent(code) + key;

  // Kopiert wird, was die App zum Beitreten braucht: Bei einer verschluesselten
  // Liste reicht der Code nicht, nur der vollstaendige Link traegt den
  // Schluessel. Die App nimmt im Dialog „Geteilte Liste hinzufuegen" beides an.
  var text = key ? location.origin + '/join/' + code + key : code;
  var button = document.getElementById('copy');
  var label = document.getElementById('copy-label');
  var hint = document.getElementById('copy-hint');
  button.setAttribute('aria-label', key ? 'Link mit Code kopieren' : 'Code kopieren');
  button.hidden = false;

  // Fallback fuer Browser ohne Clipboard-API (oder ohne Berechtigung).
  function copyBySelection() {
    var area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    var ok = false;
    try {
      ok = document.execCommand('copy');
    } catch (e) {
      ok = false;
    }
    document.body.removeChild(area);
    return ok;
  }

  var reset;
  function done(ok) {
    label.textContent = ok ? 'Kopiert' : 'Kopieren';
    hint.textContent = ok
      ? (key
          ? 'Der Link mit Code ist kopiert. In spiski unter „Geteilte Liste hinzufügen“ einfügen.'
          : 'Der Code ist kopiert. In spiski unter „Geteilte Liste hinzufügen“ einfügen.')
      : 'Kopieren ging nicht. Bitte den Code markieren und von Hand kopieren.';
    clearTimeout(reset);
    reset = setTimeout(function () {
      label.textContent = 'Kopieren';
    }, 2500);
  }

  button.addEventListener('click', function () {
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () {
        done(true);
      }, function () {
        done(copyBySelection());
      });
    } else {
      done(copyBySelection());
    }
  });
})();
