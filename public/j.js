// Kurzlink /j#<Kennung><Geheimnis> (CLAUDE.md 16): zeigt den Link, kopiert ihn
// auf Knopfdruck und verweist auf die Web-App. Alles hinter der Raute bleibt
// im Browser; diese Seite schickt es nirgends hin.
(function () {
  // Wie Teilen-Codes: Bindestriche, Gross-/Kleinschreibung und die
  // Verwechslungen O/0, I/L/1 sind egal.
  var code = location.hash.replace(/^#/, '').replace(/[^0-9A-Za-z]/g, '').toUpperCase()
    .replace(/O/g, '0').replace(/[IL]/g, '1');

  // 8 Zeichen Kennung + 12 Zeichen Geheimnis, Crockford-Base32.
  if (!/^[0-9A-HJKMNP-TV-Z]{20}$/.test(code)) {
    ['steps', 'copy-row', 'web-row'].forEach(function (id) {
      document.getElementById(id).hidden = true;
    });
    document.getElementById('intro').hidden = true;
    document.getElementById('incomplete').hidden = false;
    return;
  }

  var grouped = code.match(/.{1,4}/g).join('-');
  var link = location.origin + '/j#' + grouped;
  document.getElementById('host').textContent = location.host + '/j#';
  document.getElementById('short').textContent = grouped;
  document.getElementById('web').href = '/app/j#' + grouped;

  var row = document.getElementById('copy-row');
  var button = document.getElementById('copy');
  var label = document.getElementById('copy-label');
  var hint = document.getElementById('copy-hint');
  row.hidden = false;

  // Fallback fuer Browser ohne Clipboard-API (oder ohne Berechtigung).
  function copyBySelection() {
    var area = document.createElement('textarea');
    area.value = link;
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
    label.textContent = ok ? 'Kopiert' : 'Link kopieren';
    hint.textContent = ok
      ? 'Der Link ist kopiert. In spiski unter „Geteilte Liste hinzufügen“ einfügen.'
      : 'Kopieren ging nicht. Bitte den Link markieren und von Hand kopieren.';
    clearTimeout(reset);
    reset = setTimeout(function () {
      label.textContent = 'Link kopieren';
    }, 2500);
  }

  button.addEventListener('click', function () {
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(link).then(function () {
        done(true);
      }, function () {
        done(copyBySelection());
      });
    } else {
      done(copyBySelection());
    }
  });
})();
