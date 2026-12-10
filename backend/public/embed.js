/**
 * ECF — Edysma Centralized Forms · loader embed.js
 *
 * Vanilla JS, zero dipendenze. Per ogni elemento [data-ecf-form] sulla pagina:
 *  1. fa fetch dell'HTML del form da /api/embed/{uuid}/render
 *  2. lo inietta in uno Shadow DOM (isolamento totale del CSS)
 *  3. intercetta il submit, invia i dati in JSON e mostra l'esito.
 *
 * La base URL dell'API è ricavata dall'attributo src dello <script> (o da data-api).
 * Funziona con più form nella stessa pagina e con un singolo tag <script>.
 */
(function () {
  'use strict';

  // --- Ricava la base URL dell'API dal tag <script> corrente ---
  function resolveApiBase() {
    var current = document.currentScript;
    if (!current) {
      // Fallback: cerca uno <script> che includa "embed.js".
      var scripts = document.getElementsByTagName('script');
      for (var i = scripts.length - 1; i >= 0; i--) {
        if (scripts[i].src && scripts[i].src.indexOf('embed.js') !== -1) {
          current = scripts[i];
          break;
        }
      }
    }
    if (!current) return '';

    // data-api ha la precedenza, altrimenti deriva dall'src.
    var explicit = current.getAttribute('data-api');
    if (explicit) return explicit.replace(/\/$/, '');

    var src = current.src || '';
    // Rimuove "/embed.js" (con eventuale query) per ottenere l'origine API.
    return src.replace(/\/embed\.js(\?.*)?$/, '');
  }

  var API_BASE = resolveApiBase();

  function endpoint(uuid, action) {
    return API_BASE + '/api/embed/' + encodeURIComponent(uuid) + '/' + action;
  }

  // --- Caricamento one-time dello script reCAPTCHA nel document principale ---
  // Il rendering automatico di Google (scansione del document per [data-sitekey])
  // non troverebbe mai il div dentro lo Shadow DOM: serve rendering esplicito
  // (render=explicit), quindi grecaptcha.render() va chiamato a mano dopo il load.
  var recaptchaReady = false;
  var recaptchaCallbacks = [];

  window.__ecfRecaptchaOnLoad = function () {
    recaptchaReady = true;
    var callbacks = recaptchaCallbacks;
    recaptchaCallbacks = [];
    callbacks.forEach(function (cb) { cb(); });
  };

  function ensureRecaptchaScript(callback) {
    if (recaptchaReady && window.grecaptcha && window.grecaptcha.render) {
      callback();
      return;
    }
    recaptchaCallbacks.push(callback);
    if (document.querySelector('script[data-ecf-recaptcha]')) return; // già in caricamento

    var script = document.createElement('script');
    script.src = 'https://www.google.com/recaptcha/api.js?render=explicit&onload=__ecfRecaptchaOnLoad';
    script.async = true;
    script.defer = true;
    script.setAttribute('data-ecf-recaptcha', '1');
    document.head.appendChild(script);
  }

  // Renderizza il widget reCAPTCHA, se il form lo richiede. Il widget NON può
  // vivere dentro lo shadow root (Google reCAPTCHA non è compatibile con lo
  // Shadow DOM: le sue iframe interne vanno in conflitto con l'incapsulamento,
  // causando un SecurityError "Blocked a frame..."). Il div del widget viene
  // quindi creato nel DOM principale (figlio diretto di "container", non dello
  // shadow root) e proiettato visivamente al punto giusto tramite lo
  // <slot name="ecf-recaptcha"> presente nel form renderizzato.
  function renderRecaptchaIfPresent(form, container) {
    var sitekey = form.getAttribute('data-recaptcha-sitekey');
    if (!sitekey) return;

    var el = document.createElement('div');
    el.setAttribute('slot', 'ecf-recaptcha');
    container.appendChild(el);

    ensureRecaptchaScript(function () {
      var widgetId = window.grecaptcha.render(el, { sitekey: sitekey });
      form.__ecfRecaptchaWidgetId = widgetId;
    });
  }

  // --- Caricamento di un singolo form ---
  function loadForm(container) {
    var uuid = container.getAttribute('data-ecf-form');
    if (!uuid || container.__ecfLoaded) return;
    container.__ecfLoaded = true;

    // cache: 'no-store' + cache-buster sulla query evitano che browser o proxy
    // intermedi servano un 404 (es. form prima in bozza) o HTML vecchio dopo una modifica.
    fetch(endpoint(uuid, 'render') + '?_=' + Date.now(), { method: 'GET', cache: 'no-store' })
      .then(function (res) {
        if (!res.ok) throw new Error('Form non disponibile (' + res.status + ')');
        return res.text();
      })
      .then(function (html) {
        var shadow = container.shadowRoot || container.attachShadow({ mode: 'open' });
        shadow.innerHTML = html;
        var form = wireForm(shadow, uuid);
        if (form) renderRecaptchaIfPresent(form, container);
      })
      .catch(function (err) {
        container.textContent = 'Impossibile caricare il modulo.';
        if (window.console) console.error('[ECF]', err);
      });
  }

  // --- Collega gli handler al form dentro lo shadow root ---
  function wireForm(shadow, uuid) {
    var form = shadow.querySelector('form.ecf-form');
    if (!form) return null;

    wireDateConstraints(form);
    wireLinkedDates(form);
    wireFileInputs(form);
    wireClearErrorOnEdit(form);
    fillAutoFields(form);

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      submitForm(shadow, form, uuid);
    });

    return form;
  }

  // Rimuove l'errore visivo sul singolo campo non appena l'utente ricomincia a modificarlo.
  function wireClearErrorOnEdit(form) {
    function handleEdit(event) {
      var target = event.target;
      if (!target || !target.closest) return;
      var container = target.closest('.ecf-field');
      if (container && container.querySelector('.ecf-field-error')) {
        clearFieldError(target);
      }
    }
    form.addEventListener('input', handleEdit);
    form.addEventListener('change', handleEdit);
  }

  // --- Vincoli data lato client (solo UX: l'autorità resta FormValidator lato server) ---
  // "Escludi date passate" è già applicato nativamente dal browser via l'attributo
  // min sull'<input type="date">. "Escludi weekend" non ha un equivalente HTML: il
  // picker nativo non permette di disabilitare singoli giorni della settimana, quindi
  // annulliamo la selezione subito dopo il cambio, se cade di sabato o domenica.
  function wireDateConstraints(form) {
    var fields = form.querySelectorAll('input[type="date"][data-ecf-exclude-weekends]');
    fields.forEach(function (field) {
      field.addEventListener('change', function () {
        if (!field.value) return;
        var day = new Date(field.value + 'T00:00:00').getDay(); // 0 = domenica, 6 = sabato
        if (day === 0 || day === 6) {
          field.value = '';
          showFieldError(field, 'Il sabato e la domenica non sono disponibili per questo campo.');
        } else {
          clearFieldError(field);
        }
      });
    });
  }

  // --- Campi nascosti compilati automaticamente (validation.auto) ---
  // Lo script gira nella pagina ospite: legge URL, titolo, referrer e parametri
  // della query string. Se la sorgente è vuota resta il valore statico del campo.
  function autoValue(source) {
    try {
      if (source === 'page_url') return window.location.href;
      if (source === 'page_title') return document.title || '';
      if (source === 'referrer') return document.referrer || '';
      return new URLSearchParams(window.location.search).get(source) || '';
    } catch (e) {
      return '';
    }
  }

  function fillAutoFields(form) {
    form.querySelectorAll('input[type="hidden"][data-ecf-auto]').forEach(function (input) {
      var value = autoValue(input.getAttribute('data-ecf-auto'));
      if (value) input.value = value.slice(0, 1000);
    });
  }

  // --- Date collegate (validation.min_field / max_field) ---
  // Es. "Data arrivo" con data-ecf-min-field="data_partenza": il picker non
  // propone date precedenti alla partenza e un valore incoerente viene segnalato
  // subito. Solo UX: il confronto autoritativo lo fa FormValidator lato server.
  function wireLinkedDates(form) {
    form.querySelectorAll('input[type="date"][data-ecf-min-field], input[type="date"][data-ecf-max-field]').forEach(function (field) {
      var baseMin = field.getAttribute('min') || '';
      var baseMax = field.getAttribute('max') || '';
      var minSrc = field.dataset.ecfMinField ? form.querySelector('input[type="date"][name="' + field.dataset.ecfMinField + '"]') : null;
      var maxSrc = field.dataset.ecfMaxField ? form.querySelector('input[type="date"][name="' + field.dataset.ecfMaxField + '"]') : null;

      function labelOf(input) {
        var l = input && input.id ? form.querySelector('label[for="' + input.id + '"]') : null;
        return l ? l.firstChild.textContent.trim() : 'l\'altra data';
      }

      function sync() {
        // Le date ISO YYYY-MM-DD sono confrontabili come stringhe.
        var min = baseMin, max = baseMax;
        if (minSrc && minSrc.value && minSrc.value > min) min = minSrc.value;
        if (maxSrc && maxSrc.value && (!max || maxSrc.value < max)) max = maxSrc.value;
        if (min) field.setAttribute('min', min); else field.removeAttribute('min');
        if (max) field.setAttribute('max', max); else field.removeAttribute('max');

        if (!field.value) return;
        if (minSrc && minSrc.value && field.value < minSrc.value) {
          showFieldError(field, 'Questa data non può essere precedente a "' + labelOf(minSrc) + '".');
        } else if (maxSrc && maxSrc.value && field.value > maxSrc.value) {
          showFieldError(field, 'Questa data non può essere successiva a "' + labelOf(maxSrc) + '".');
        } else if (field.classList.contains('is-invalid')) {
          clearFieldError(field);
        }
      }

      [minSrc, maxSrc, field].forEach(function (el) {
        if (el) el.addEventListener('change', sync);
      });
      sync();
    });
  }

  // --- Campi file: controlli UX immediati (numero, formato, dimensione) ---
  // L'autorità resta il server (formato verificato sul contenuto reale); qui
  // si evita solo all'utente di scoprire l'errore dopo un upload lungo.
  var FILE_TYPE_MIMES = {
    jpg: ['image/jpeg', 'image/pjpeg'], png: ['image/png'], gif: ['image/gif'], webp: ['image/webp'],
    pdf: ['application/pdf'], doc: ['application/msword'],
    docx: ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    xls: ['application/vnd.ms-excel'],
    xlsx: ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
  };
  var FILE_TYPE_EXT = { jpg: ['jpg', 'jpeg'], png: ['png'], gif: ['gif'], webp: ['webp'], pdf: ['pdf'], doc: ['doc'], docx: ['docx'], xls: ['xls'], xlsx: ['xlsx'] };

  function fileMatchesAccept(file, tokens) {
    var ext = (file.name.split('.').pop() || '').toLowerCase();
    for (var i = 0; i < tokens.length; i++) {
      var t = tokens[i];
      if ((FILE_TYPE_MIMES[t] || []).indexOf(file.type) !== -1) return true;
      if ((FILE_TYPE_EXT[t] || []).indexOf(ext) !== -1) return true;
    }
    return false;
  }

  // Elenco dei file scelti sotto il campo: miniatura per le immagini, icona con
  // estensione per i documenti, nome, dimensione e pulsante per rimuovere.
  // Le selezioni successive si sommano (fino a max_files): l'elenco "vero" è
  // input.__ecfFiles, risincronizzato in input.files tramite DataTransfer così
  // required nativo e invio multipart restano coerenti con ciò che si vede.
  var canEditFileList = (function () {
    try { return typeof DataTransfer === 'function' && !!new DataTransfer().items; } catch (e) { return false; }
  })();

  function formatBytes(n) {
    if (n < 1024) return n + ' B';
    if (n < 1048576) return Math.round(n / 1024) + ' KB';
    return (n / 1048576).toFixed(1).replace('.', ',') + ' MB';
  }

  function fileKey(f) { return f.name + '|' + f.size + '|' + f.lastModified; }

  function syncInputFiles(input) {
    if (!canEditFileList) return;
    var dt = new DataTransfer();
    input.__ecfFiles.forEach(function (f) { dt.items.add(f); });
    input.files = dt.files;
  }

  function fileIcon(file) {
    var ext = (file.name.split('.').pop() || '').toUpperCase().slice(0, 4);
    var span = document.createElement('span');
    span.className = 'ecf-file-icon';
    span.setAttribute('aria-hidden', 'true');
    span.innerHTML = '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>';
    var label = document.createElement('span');
    label.className = 'ecf-file-ext';
    label.textContent = ext;
    span.appendChild(label);
    return span;
  }

  function renderFileList(input) {
    var list = input.__ecfList;
    if (!list) {
      list = document.createElement('ul');
      list.className = 'ecf-file-list';
      input.insertAdjacentElement('afterend', list);
      input.__ecfList = list;
    }
    (input.__ecfUrls || []).forEach(function (u) { URL.revokeObjectURL(u); });
    input.__ecfUrls = [];
    list.innerHTML = '';

    var files = input.__ecfFiles || [];
    list.hidden = files.length === 0;
    files.forEach(function (file, index) {
      var li = document.createElement('li');
      li.className = 'ecf-file-item';

      var media;
      if (/^image\//.test(file.type) && window.URL) {
        media = document.createElement('img');
        media.className = 'ecf-file-thumb';
        media.alt = '';
        var url = URL.createObjectURL(file);
        input.__ecfUrls.push(url);
        media.src = url;
        // Formati che il browser non sa mostrare (es. HEIC): si torna all'icona.
        media.onerror = function () { media.replaceWith(fileIcon(file)); };
      } else {
        media = fileIcon(file);
      }
      li.appendChild(media);

      var info = document.createElement('span');
      info.className = 'ecf-file-info';
      var name = document.createElement('span');
      name.className = 'ecf-file-name';
      name.textContent = file.name;
      name.title = file.name;
      var size = document.createElement('span');
      size.className = 'ecf-file-size';
      size.textContent = formatBytes(file.size);
      info.appendChild(name);
      info.appendChild(size);
      li.appendChild(info);

      if (canEditFileList) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'ecf-file-remove';
        btn.setAttribute('aria-label', 'Rimuovi ' + file.name);
        btn.textContent = '×';
        btn.addEventListener('click', function () {
          input.__ecfFiles.splice(index, 1);
          syncInputFiles(input);
          clearFieldError(input);
          renderFileList(input);
          input.focus();
        });
        li.appendChild(btn);
      }
      list.appendChild(li);
    });
  }

  function resetFileInputs(form) {
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
      input.__ecfFiles = [];
      syncInputFiles(input);
      renderFileList(input);
    });
  }

  function wireFileInputs(form) {
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
      input.__ecfFiles = [];
      input.addEventListener('change', function () {
        clearFieldError(input);
        var max = parseInt(input.getAttribute('data-ecf-max-files') || '1', 10);
        var tokens = (input.getAttribute('data-ecf-accept') || '').split(',').filter(Boolean);
        var picked = Array.prototype.slice.call(input.files || []);
        var errors = [];

        // Senza DataTransfer (browser molto vecchi) la nuova scelta sostituisce la precedente.
        var current = canEditFileList && max > 1 ? input.__ecfFiles.slice() : [];
        var seen = {};
        current.forEach(function (f) { seen[fileKey(f)] = true; });

        picked.forEach(function (f) {
          if (seen[fileKey(f)]) return;
          if (tokens.length && !fileMatchesAccept(f, tokens)) {
            errors.push('"' + f.name + '" non è in un formato ammesso.');
            return;
          }
          if (current.length >= max) {
            if (errors.indexOf('max') === -1) errors.push('max');
            return;
          }
          seen[fileKey(f)] = true;
          current.push(f);
        });

        if (!canEditFileList && errors.length) {
          current = [];
          input.value = '';
        }
        input.__ecfFiles = current;
        syncInputFiles(input);
        renderFileList(input);

        if (errors.length) {
          showFieldError(input, errors.map(function (e) {
            return e === 'max' ? 'Puoi caricare al massimo ' + max + ' file: quelli in più non sono stati aggiunti.' : e;
          }).join(' '));
        }
      });
    });
  }

  // --- Ridimensionamento immagini lato client ---
  // Le foto da smartphone pesano 3-10 MB: ridurle a 1920 px prima dell'invio
  // tiene la richiesta sotto i limiti del server e accelera l'upload su mobile.
  // GIF escluse (perderebbero l'animazione); in caso di errore si invia l'originale.
  var IMAGE_MAX_SIDE = 1920;
  var RESIZE_THRESHOLD_BYTES = 1024 * 1024;

  function prepareFile(file) {
    var resizable = ['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) !== -1;
    if (!resizable || !window.URL || !document.createElement('canvas').toBlob) {
      return Promise.resolve(file);
    }

    return new Promise(function (resolve) {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        URL.revokeObjectURL(url);
        var w = img.naturalWidth, h = img.naturalHeight;
        var ratio = Math.min(1, IMAGE_MAX_SIDE / Math.max(w, h));
        if (ratio === 1 && file.size <= RESIZE_THRESHOLD_BYTES) {
          resolve(file);
          return;
        }
        var canvas = document.createElement('canvas');
        canvas.width = Math.round(w * ratio);
        canvas.height = Math.round(h * ratio);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        // PNG resta PNG (trasparenze); JPEG e WEBP diventano JPEG.
        var asPng = file.type === 'image/png';
        canvas.toBlob(function (blob) {
          if (!blob || blob.size >= file.size) {
            resolve(file);
            return;
          }
          var name = asPng ? file.name : file.name.replace(/\.[^.]+$/, '') + '.jpg';
          resolve({ blob: blob, name: name });
        }, asPng ? 'image/png' : 'image/jpeg', 0.85);
      };
      img.onerror = function () {
        URL.revokeObjectURL(url);
        resolve(file);
      };
      img.src = url;
    });
  }

  // Costruisce il corpo multipart: stessi valori del JSON (array come key[])
  // più i file, già ridimensionati. Usato solo se il form ha campi file.
  function buildMultipart(form, data) {
    var fd = new FormData();
    Object.keys(data).forEach(function (key) {
      var value = data[key];
      if (Array.isArray(value)) {
        value.forEach(function (v) { fd.append(key + '[]', v); });
      } else {
        fd.append(key, value == null ? '' : value);
      }
    });

    var jobs = [];
    var errors = {};
    form.querySelectorAll('input[type="file"]').forEach(function (input) {
      var maxBytes = parseInt(input.getAttribute('data-ecf-max-bytes') || '0', 10);
      Array.prototype.forEach.call(input.files || [], function (file) {
        jobs.push(prepareFile(file).then(function (prepared) {
          var blob = prepared.blob || prepared;
          if (maxBytes && blob.size > maxBytes) {
            errors[input.name] = '"' + file.name + '" è troppo grande (max ' + Math.round(maxBytes / 1048576) + ' MB).';
            return null;
          }
          return { key: input.name + '[]', blob: blob, name: prepared.name || file.name };
        }));
      });
    });

    // Il ridimensionamento finisce in ordine sparso: si accoda nel FormData
    // solo alla fine, nell'ordine in cui l'utente vede i file.
    return Promise.all(jobs).then(function (parts) {
      parts.forEach(function (p) { if (p) fd.append(p.key, p.blob, p.name); });
      if (Object.keys(errors).length) {
        var err = new Error('file-too-large');
        err.fieldErrors = errors;
        throw err;
      }
      return fd;
    });
  }

  // --- Pre-validazione client-side (solo UX: l'autorità resta FormValidator lato server) ---
  // Intercetta subito campi obbligatori vuoti e vincoli base prima del fetch,
  // dando feedback istantaneo ed evitando round-trip 422 inutili nei log.
  function validateFormClient(form, data) {
    var errors = {};
    var checkedRadios = {};

    // 1. Gruppi checkbox obbligatori (nessun attributo HTML required sui singoli input).
    form.querySelectorAll('fieldset.ecf-field-checkbox[data-ecf-required="1"]').forEach(function (fs) {
      var boxes = fs.querySelectorAll('input[type="checkbox"]');
      if (!boxes.length) return;
      var anyChecked = false;
      boxes.forEach(function (cb) { if (cb.checked) anyChecked = true; });
      if (!anyChecked) {
        var rawName = boxes[0].name || '';
        var key = rawName.slice(-2) === '[]' ? rawName.slice(0, -2) : rawName;
        if (key) {
          errors[key] = boxes.length > 1 ? 'Seleziona almeno un\'opzione.' : 'Campo obbligatorio.';
        }
      }
    });

    // 2. Controlli standard (input, textarea, select).
    form.querySelectorAll('input, textarea, select').forEach(function (el) {
      var rawName = el.name;
      if (!rawName || rawName === '_ecf_hp' || el.type === 'hidden') return;
      var key = rawName.slice(-2) === '[]' ? rawName.slice(0, -2) : rawName;
      if (errors[key]) return;

      if (el.type === 'radio') {
        if (checkedRadios[key]) return;
        checkedRadios[key] = true;
        var radios = form.querySelectorAll('input[type="radio"][name="' + key + '"]');
        var isReq = false;
        var anySel = false;
        radios.forEach(function (r) {
          if (r.required) isReq = true;
          if (r.checked) anySel = true;
        });
        if (isReq && !anySel) {
          errors[key] = 'Seleziona un\'opzione.';
        }
        return;
      }

      if (el.type === 'checkbox') {
        if (el.required && !el.checked) {
          var isPrivacy = !!(el.closest && el.closest('.ecf-field-privacy_consent'));
          errors[key] = isPrivacy ? 'Devi accettare l\'informativa per proseguire.' : 'Campo obbligatorio.';
        }
        return;
      }

      if (el.type === 'file') {
        if (el.required) {
          var count = (el.__ecfFiles && el.__ecfFiles.length) || (el.files && el.files.length) || 0;
          if (count === 0) {
            errors[key] = 'Carica almeno un file.';
          }
        }
        return;
      }

      var val = String(el.value == null ? '' : el.value).trim();
      if (el.required && val === '') {
        errors[key] = 'Campo obbligatorio.';
        return;
      }
      if (val === '') return;

      if (el.type === 'email' && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(val)) {
        errors[key] = 'Inserisci un indirizzo email valido.';
        return;
      }

      var minLen = parseInt(el.getAttribute('minlength') || '0', 10);
      if (minLen > 0 && val.length < minLen) {
        errors[key] = 'Inserisci almeno ' + minLen + ' caratteri.';
        return;
      }

      var maxLen = parseInt(el.getAttribute('maxlength') || '0', 10);
      if (maxLen > 0 && val.length > maxLen) {
        errors[key] = 'Massimo ' + maxLen + ' caratteri.';
        return;
      }

      if (el.type === 'number') {
        var num = Number(val);
        if (isNaN(num)) {
          errors[key] = 'Inserisci un numero valido.';
          return;
        }
        var minAttr = el.getAttribute('min');
        var maxAttr = el.getAttribute('max');
        if (minAttr !== null && minAttr !== '' && num < Number(minAttr)) {
          errors[key] = 'Il valore minimo consentito è ' + minAttr + '.';
          return;
        }
        if (maxAttr !== null && maxAttr !== '' && num > Number(maxAttr)) {
          errors[key] = 'Il valore massimo consentito è ' + maxAttr + '.';
          return;
        }
      }

      if (el.type === 'date') {
        var minDate = el.getAttribute('min');
        var maxDate = el.getAttribute('max');
        if (minDate && val < minDate) {
          errors[key] = 'La data non può essere precedente al ' + minDate + '.';
          return;
        }
        if (maxDate && val > maxDate) {
          errors[key] = 'La data non può essere successiva al ' + maxDate + '.';
          return;
        }
      }
    });

    return errors;
  }

  function submitForm(shadow, form, uuid) {
    clearErrors(shadow);

    var button = form.querySelector('.ecf-submit');
    var messageBox = shadow.querySelector('.ecf-message');
    var data = collectValues(form);
    data.source_url = window.location.href;

    // Lettura esplicita per widget id (non il nome DOM "g-recaptcha-response":
    // con più form reCAPTCHA nella stessa pagina Google lo rinomina con suffissi).
    if (form.__ecfRecaptchaWidgetId !== undefined && window.grecaptcha) {
      data['g-recaptcha-response'] = window.grecaptcha.getResponse(form.__ecfRecaptchaWidgetId);
    }

    var clientErrors = validateFormClient(form, data);
    if (Object.keys(clientErrors).length > 0) {
      renderErrors(shadow, form, clientErrors);
      showMessage(messageBox, 'Controlla i campi evidenziati.', 'is-error');
      var firstInvalid = form.querySelector('.is-invalid');
      if (firstInvalid && typeof firstInvalid.focus === 'function') {
        firstInvalid.focus();
      }
      return;
    }

    if (form.__ecfRecaptchaWidgetId !== undefined && window.grecaptcha && !data['g-recaptcha-response']) {
      showMessage(messageBox, 'Completa la verifica reCAPTCHA prima di inviare.', 'is-error');
      return;
    }

    if (button) button.disabled = true;

    // Form senza campi file: richiesta JSON identica a prima (retrocompatibilità).
    // Con campi file: multipart, senza Content-Type esplicito (lo imposta il
    // browser con il boundary corretto).
    var hasFiles = !!form.querySelector('input[type="file"]');
    var bodyPromise = hasFiles
      ? buildMultipart(form, data).then(function (fd) { return { body: fd }; })
      : Promise.resolve({ body: JSON.stringify(data), headers: { 'Content-Type': 'application/json' } });

    if (hasFiles) form.setAttribute('aria-busy', 'true');

    bodyPromise
      .then(function (req) {
        return fetch(endpoint(uuid, 'submit'), { method: 'POST', headers: req.headers || {}, body: req.body });
      }, function (err) {
        if (err && err.fieldErrors) {
          renderErrors(shadow, form, err.fieldErrors);
          showMessage(messageBox, 'Controlla i campi evidenziati.', 'is-error');
        }
        throw err;
      })
      .then(function (res) {
        // Un 413 può arrivare dal web server o da PHP con un corpo non JSON.
        return res.json().catch(function () { return {}; }).then(function (body) {
          return { status: res.status, body: body || {} };
        });
      })
      .then(function (result) {
        if (result.status >= 200 && result.status < 300 && result.body.success) {
          var redirectUrl = result.body.data && result.body.data.redirect_url;
          if (redirectUrl) {
            window.location.href = redirectUrl;
            return;
          }
          form.reset();
          resetFileInputs(form);
          showMessage(messageBox, result.body.message || 'Inviato con successo.', 'is-success');
        } else if (result.status === 422 && result.body.errors) {
          renderErrors(shadow, form, result.body.errors);
          showMessage(messageBox, result.body.message || 'Controlla i campi evidenziati.', 'is-error');
        } else if (result.status === 413) {
          showMessage(messageBox, result.body.message || 'I file allegati sono troppo grandi. Riduci il numero o la dimensione dei file e riprova.', 'is-error');
        } else {
          showMessage(messageBox, result.body.message || 'Si è verificato un errore.', 'is-error');
        }
      })
      .catch(function (err) {
        if (err && err.fieldErrors) return; // errori già mostrati sui campi
        showMessage(messageBox, 'Errore di rete. Riprova.', 'is-error');
      })
      .finally(function () {
        if (button) button.disabled = false;
        form.removeAttribute('aria-busy');
        // I token reCAPTCHA v2 sono monouso: reset dopo ogni tentativo.
        if (form.__ecfRecaptchaWidgetId !== undefined && window.grecaptcha) {
          window.grecaptcha.reset(form.__ecfRecaptchaWidgetId);
        }
      });
  }

  // --- Raccoglie i valori dei campi del form ---
  function collectValues(form) {
    var data = {};
    var elements = form.querySelectorAll('input, textarea, select');

    elements.forEach(function (el) {
      var name = el.name;
      if (!name) return;
      // I file viaggiano a parte (multipart): il value di un input file è solo "C:\\fakepath\\...".
      if (el.type === 'file') return;

      // checkbox multipli: name="key[]"
      if (name.slice(-2) === '[]') {
        var key = name.slice(0, -2);
        if (!Array.isArray(data[key])) data[key] = [];
        if (el.checked) data[key].push(el.value);
        return;
      }

      if (el.type === 'checkbox') {
        data[name] = el.checked ? (el.value || '1') : '';
        return;
      }

      if (el.type === 'radio') {
        if (el.checked) data[name] = el.value;
        else if (!(name in data)) data[name] = '';
        return;
      }

      data[name] = el.value;
    });

    return data;
  }

  // --- Gestione messaggi ed errori ---
  function showMessage(box, text, cls) {
    if (!box) return;
    box.textContent = text;
    box.classList.remove('is-success', 'is-error');
    box.classList.add(cls);
    box.hidden = false;
  }

  function clearErrors(shadow) {
    shadow.querySelectorAll('.ecf-field-error').forEach(function (el) { el.remove(); });
    shadow.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
    var box = shadow.querySelector('.ecf-message');
    if (box) { box.hidden = true; box.textContent = ''; }
  }

  function renderErrors(shadow, form, errors) {
    Object.keys(errors).forEach(function (key) {
      var messages = errors[key];
      var field = form.querySelector('[name="' + key + '"], [name="' + key + '[]"]');
      if (field) {
        showFieldError(field, Array.isArray(messages) ? messages.join(' ') : String(messages));
      }
    });
  }

  // --- Errore per singolo campo: usato sia dagli errori 422 del server sia dai vincoli lato client ---
  function showFieldError(field, message) {
    clearFieldError(field);
    if (field.classList) field.classList.add('is-invalid');

    var container = field.closest('.ecf-field');
    if (container) {
      var p = document.createElement('p');
      p.className = 'ecf-field-error';
      p.textContent = message;
      container.appendChild(p);
    }
  }

  function clearFieldError(field) {
    if (field.classList) field.classList.remove('is-invalid');
    var container = field.closest('.ecf-field');
    if (container) {
      var existing = container.querySelector('.ecf-field-error');
      if (existing) existing.remove();
    }
  }

  // --- Avvio: trova tutti i form e caricali ---
  function init() {
    var containers = document.querySelectorAll('[data-ecf-form]');
    containers.forEach(loadForm);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
