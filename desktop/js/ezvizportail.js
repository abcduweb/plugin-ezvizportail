/* This file is part of Jeedom.
 *
 * Jeedom is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/* Permet la réorganisation des commandes dans l'équipement */
$("#table_cmd").sortable({
  axis: "y",
  cursor: "move",
  items: ".cmd",
  placeholder: "ui-state-highlight",
  tolerance: "intersect",
  forcePlaceholderSize: true
})

/* Détection des appareils du compte Ezviz */
$('#bt_ezvizDetect').off('click').on('click', function () {
  $.ajax({
    type: 'POST',
    url: 'plugins/ezvizportail/core/ajax/ezvizportail.ajax.php',
    data: {action: 'devices'},
    dataType: 'json',
    global: false,
    error: function (request, status, error) { handleAjaxError(request, status, error) },
    success: function (reply) {
      if (reply.state != 'ok') {
        $('#div_alert').showAlert({message: reply.result, level: 'danger'})
        return
      }
      var devices = reply.result
      if (!devices.length) {
        $('#div_alert').showAlert({message: '{{Aucun appareil trouvé sur ce compte Ezviz.}}', level: 'warning'})
        return
      }
      var options = []
      devices.forEach(function (device) {
        var hint = device.category === 'BDoorBell' ? ' – ' + '{{platine extérieure}}' : (device.category === 'DBScreen' ? ' – ' + '{{moniteur intérieur}}' : '')
        options.push({
          text: device.name + ' (' + device.serial + ')' + hint,
          value: device.serial
        })
      })
      bootbox.prompt({
        title: '{{Choisissez la platine extérieure (celle qui commande le portail)}}',
        inputType: 'select',
        inputOptions: options,
        callback: function (result) {
          if (result) {
            $('.eqLogicAttr[data-l1key=configuration][data-l2key=serial]').value(result)
          }
        }
      })
    }
  })
})


/* Sélecteurs de commandes : la commande choisie s'ajoute à la liste (séparateur &&) */
function ezvizAppendCmd(key, filter) {
  jeedom.cmd.getSelectModal({cmd: filter}, function (result) {
    const input = $('.eqLogicAttr[data-l1key=configuration][data-l2key=' + key + ']')
    const current = (input.value() || '').trim()
    if (current === '' || current.indexOf(result.human) !== -1) {
      input.value(current === '' ? result.human : current)
    } else {
      input.value(current + ' && ' + result.human)
    }
  })
}

/* Commande de notification */
$('#bt_ezvizNotifCmd').off('click').on('click', function () {
  ezvizAppendCmd('notif_cmd', {type: 'action', subType: 'message'})
})

/* Sélecteurs génériques (capteur, présence, notifications) */
$('.ezvizCmdPicker').off('click').on('click', function () {
  const key = $(this).data('key')
  const filter = key === 'capteur_cmd' ? {type: 'info', subType: 'binary'} : (key === 'presence_cmds' ? {type: 'info'} : {type: 'action', subType: 'message'})
  if (key === 'capteur_cmd') {
    jeedom.cmd.getSelectModal({cmd: filter}, function (result) {
      $('.eqLogicAttr[data-l1key=configuration][data-l2key=capteur_cmd]').value(result.human)
    })
    return
  }
  ezvizAppendCmd(key, filter)
})

/* Condition : insère une commande à la position du curseur */
$('#bt_ezvizCondCmd').off('click').on('click', function () {
  jeedom.cmd.getSelectModal({cmd: {type: 'info'}}, function (result) {
    const input = $('.eqLogicAttr[data-l1key=configuration][data-l2key=auto_condition]')
    const current = input.value() || ''
    input.value((current ? current + ' ' : '') + result.human)
  })
})

/* Approche automatique */
$('#bt_ezvizAutoCmd').off('click').on('click', function () {
  ezvizAppendCmd('auto_cmds', {type: 'info'})
})
$('#bt_ezvizAutoNotif').off('click').on('click', function () {
  ezvizAppendCmd('auto_notif_cmd', {type: 'action', subType: 'message'})
})
$('#bt_ezvizAutoHere').off('click').on('click', function () {
  const ref = $('.eqLogicAttr[data-l1key=configuration][data-l2key=auto_cmds]').value()
  if (!ref) {
    $('#div_alert').showAlert({message: '{{Choisissez d\'abord une commande de position}}', level: 'warning'})
    return
  }
  ezvizAjax({action: 'approachPosition', cmd: ref}, function (pos) {
    $('.eqLogicAttr[data-l1key=configuration][data-l2key=auto_lat]').value(pos.lat)
    $('.eqLogicAttr[data-l1key=configuration][data-l2key=auto_lng]').value(pos.lng)
    $('#div_alert').showAlert({message: '{{Position reprise}} (' + (pos.date || '') + '). {{Pensez à enregistrer.}}', level: 'success'})
  })
})

function ezvizShowApproach(id) {
  const box = $('#ezvizApproach')
  ezvizAjax({action: 'approachStatus', id: id}, function (rows) {
    box.empty()
    if (!rows.length) {
      box.append($('<i>').text('{{Aucune commande de position suivie.}}'))
      return
    }
    rows.forEach(function (row) {
      let txt = row.cmd + ' : '
      if (row.distance === null) {
        txt += '{{pas encore de position reçue}}'
      } else {
        txt += row.distance + ' m'
        txt += row.inside ? ' – {{dans la zone}}' : ''
        txt += row.armed ? ' – {{ouverture au retour armée}}' : ''
        txt += ' ({{relevé du}} ' + row.time + ')'
      }
      box.append($('<div>').text(txt))
    })
  })
}

/* Photo / vidéo */
function ezvizAjax(data, success) {
  $.ajax({
    type: 'POST',
    url: 'plugins/ezvizportail/core/ajax/ezvizportail.ajax.php',
    data: data,
    dataType: 'json',
    global: false,
    error: function (request, status, error) { handleAjaxError(request, status, error) },
    success: function (reply) {
      if (reply.state != 'ok') {
        $('#div_alert').showAlert({message: reply.result, level: 'danger'})
        return
      }
      success(reply.result)
    }
  })
}

function ezvizEqId() {
  return $('.eqLogicAttr[data-l1key=id]').value()
}

function ezvizShowSnapshot(img) {
  var id = ezvizEqId()
  if (!id) { return }
  $('#ezvizPreview').attr('src', 'plugins/ezvizportail/core/php/media.php?eq=' + id + '&type=snapshot&img=' + (img || 'last') + '&t=' + Date.now()).show()
  $('#bt_ezvizLive').data('live', 0).html('<i class="fas fa-play"></i> {{Vidéo en direct}}')
}

$('#ezvizPreview').off('error').on('error', function () { $(this).hide() })

$('#bt_ezvizPhoto').off('click').on('click', function () {
  var btn = $(this).addClass('disabled')
  ezvizAjax({action: 'photo', id: ezvizEqId()}, function () {
    btn.removeClass('disabled')
    ezvizShowSnapshot('capture')
  })
  setTimeout(function () { btn.removeClass('disabled') }, 20000)
})

$('#bt_ezvizLive').off('click').on('click', function () {
  var id = ezvizEqId()
  if (!id) { return }
  if ($(this).data('live') == 1) {
    ezvizShowSnapshot('last')
  ezvizShowApproach(_eqLogic.id)
  ezvizShowHistory(_eqLogic.id)
    return
  }
  $(this).data('live', 1).html('<i class="fas fa-stop"></i> {{Arrêter la vidéo}}')
  $('#ezvizPreview').attr('src', 'plugins/ezvizportail/core/php/media.php?eq=' + id + '&type=mjpeg&t=' + Date.now()).show()
})

function ezvizShowHistory(id) {
  $('#bt_ezvizHistory').attr('href', 'plugins/ezvizportail/core/php/history.php?eq=' + id)
  ezvizAjax({action: 'history', id: id, limit: 15}, function (data) {
    const body = $('#ezvizJournal tbody').empty()
    if (!data.journal.length) {
      body.append($('<tr>').append($('<td colspan="3">').append($('<i>').text('{{Aucun événement pour l\'instant.}}'))))
    }
    data.journal.forEach(function (entry) {
      const tr = $('<tr>')
      tr.append($('<td>').text(entry.date))
      tr.append($('<td>').text(entry.label))
      tr.append($('<td>').text(entry.source || ''))
      body.append(tr)
    })
    const clips = $('#ezvizClips').empty()
    data.clips.slice(0, 3).forEach(function (clip) {
      clips.append($('<div style="margin-bottom:6px;">')
        .append($('<video controls preload="none" style="max-width:100%;border-radius:4px;">').attr('src', clip.url))
        .append($('<div class="small">').text(clip.date)))
    })
  })
}

$('#bt_ezvizClip').off('click').on('click', function () {
  const id = ezvizEqId()
  if (!id) { return }
  ezvizAjax({action: 'recordClip', id: id}, function () {
    $('#div_alert').showAlert({message: '{{Enregistrement lancé : le clip apparaîtra dans l\'historique dans quelques secondes.}}', level: 'success'})
    setTimeout(function () { ezvizShowHistory(id) }, 25000)
  })
})

function printEqLogic(_eqLogic) {
  $('#ezvizUrls tbody').empty()
  if (!_eqLogic || !_eqLogic.id) { return }
  ezvizShowSnapshot('last')
  ezvizShowApproach(_eqLogic.id)
  ezvizShowHistory(_eqLogic.id)
  ezvizAjax({action: 'mediaUrls', id: _eqLogic.id}, function (urls) {
    var body = $('#ezvizUrls tbody')
    urls.forEach(function (row) {
      var tr = $('<tr>')
      tr.append($('<td style="white-space:nowrap;">').text(row.label))
      tr.append($('<td>').append($('<code>').text(row.url)))
      body.append(tr)
    })
  })
}

/* Fonction permettant l'affichage des commandes dans l'équipement */
function addCmdToTable(_cmd) {
  if (!isset(_cmd)) {
    var _cmd = {configuration: {}}
  }
  if (!isset(_cmd.configuration)) {
    _cmd.configuration = {}
  }
  var tr = '<tr class="cmd" data-cmd_id="' + init(_cmd.id) + '">'
  tr += '<td class="hidden-xs">'
  tr += '<span class="cmdAttr" data-l1key="id"></span>'
  tr += '</td>'
  tr += '<td>'
  tr += '<div class="input-group">'
  tr += '<input class="cmdAttr form-control input-sm roundedLeft" data-l1key="name" placeholder="{{Nom de la commande}}">'
  tr += '<span class="input-group-btn"><a class="cmdAction btn btn-sm btn-default" data-l1key="chooseIcon" title="{{Choisir une icône}}"><i class="fas fa-icons"></i></a></span>'
  tr += '<span class="cmdAttr input-group-addon roundedRight" data-l1key="display" data-l2key="icon" style="font-size:19px;padding:0 5px 0 0!important;"></span>'
  tr += '</div>'
  tr += '</td>'
  tr += '<td>'
  tr += '<span class="type" type="' + init(_cmd.type) + '">' + jeedom.cmd.availableType() + '</span>'
  tr += '<span class="subType" subType="' + init(_cmd.subType) + '"></span>'
  tr += '</td>'
  tr += '<td>'
  tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isVisible" checked/>{{Afficher}}</label> '
  if (init(_cmd.type) == 'info') {
    tr += '<label class="checkbox-inline"><input type="checkbox" class="cmdAttr" data-l1key="isHistorized" checked/>{{Historiser}}</label> '
  }
  tr += '</td>'
  tr += '<td>'
  if (is_numeric(_cmd.id)) {
    tr += '<a class="btn btn-default btn-xs cmdAction" data-action="configure"><i class="fas fa-cogs"></i></a> '
    tr += '<a class="btn btn-success btn-xs cmdAction" data-action="test"><i class="fas fa-rss"></i> {{Tester}}</a>'
  }
  tr += '</td>'
  tr += '</tr>'
  $('#table_cmd tbody').append(tr)
  var tr = $('#table_cmd tbody tr').last()
  tr.setValues(_cmd, '.cmdAttr')
  jeedom.cmd.changeType(tr, init(_cmd.subType))
}
