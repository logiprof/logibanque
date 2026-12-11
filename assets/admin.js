/* LogiBanque – administration */
(function () {
  'use strict';
  // Liste des questions : ligne modifiée = marquée, pour n'enregistrer que les changements.
  var form = document.getElementById('lb-qform');
  if (form) {
    var dirty = document.getElementById('lb-dirty');
    form.addEventListener('change', function (e) {
      var tr = e.target.closest('tr[data-id]');
      if (tr && !e.target.matches('input[name="ids[]"]')) {
        tr.querySelector('.lb-dirty').value = '1';
        tr.classList.add('lb-changed');
        if (dirty) dirty.hidden = false;
      }
    });
    var act = document.getElementById('lb-bulk-action'), mot = document.getElementById('lb-bulk-mot');
    if (act && mot) act.addEventListener('change', function () { mot.hidden = act.value.indexOf('mot_') !== 0; });
  }
  var all = document.getElementById('lb-all');
  if (all) all.addEventListener('change', function () {
    document.querySelectorAll('.lb-cb input[type=checkbox]').forEach(function (c) { if (c !== all) c.checked = all.checked; });
  });
  // Éditeur : champs selon le type de question.
  var qe = document.querySelector('.lb-qe');
  if (qe) {
    var type = document.getElementById('lb_type');
    var show = function () {
      qe.querySelectorAll('.lb-f').forEach(function (f) { f.classList.toggle('on', f.dataset.for.split(' ').indexOf(type.value) > -1); });
    };
    type.addEventListener('change', show); show();
    // Domaine proposé d'après le module.
    var mod = document.getElementById('lb_module'), dom = document.getElementById('lb_domaine');
    if (mod && dom) mod.addEventListener('change', function () {
      var o = mod.options[mod.selectedIndex];
      if (o && o.dataset.domaine && !dom.value) dom.value = o.dataset.domaine;
    });
    // Image : médiathèque de WordPress.
    var pick = document.getElementById('lb_media_pick'), clear = document.getElementById('lb_media_clear');
    var input = document.getElementById('lb_media'), prev = document.getElementById('lb_media_prev'), frame;
    if (pick && window.wp && wp.media) pick.addEventListener('click', function () {
      frame = frame || wp.media({ title: 'Image de la question', library: { type: 'image' }, multiple: false });
      frame.off('select').on('select', function () {
        var a = frame.state().get('selection').first().toJSON();
        input.value = a.id;
        var url = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url);
        prev.innerHTML = '<img src="' + url + '" alt="" style="max-width:240px;height:auto;display:block;margin:6px 0">';
        clear.hidden = false;
      });
      frame.open();
    });
    if (clear) clear.addEventListener('click', function () { input.value = '0'; prev.innerHTML = ''; clear.hidden = true; });
  }
})();
