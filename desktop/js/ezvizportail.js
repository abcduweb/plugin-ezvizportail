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


/* Commande de notification */
$('#bt_ezvizNotifCmd').off('click').on('click', function () {
  jeedom.cmd.getSelectModal({cmd: {type: 'action', subType: 'message'}}, function (result) {
    const input = $('.eqLogicAttr[data-l1key=configuration][data-l2key=notif_cmd]')
    const current = (input.value() || '').trim()
    if (current === '' || current.indexOf(result.human) !== -1) {
      input.value(current === '' ? result.human : current)
    } else {
      input.value(current + ' && ' + result.human)
    }
  })
})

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
    return
  }
  $(this).data('live', 1).html('<i class="fas fa-stop"></i> {{Arrêter la vidéo}}')
  $('#ezvizPreview').attr('src', 'plugins/ezvizportail/core/php/media.php?eq=' + id + '&type=mjpeg&t=' + Date.now()).show()
})

function printEqLogic(_eqLogic) {
  $('#ezvizUrls tbody').empty()
  if (!_eqLogic || !_eqLogic.id) { return }
  ezvizShowSnapshot('last')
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
