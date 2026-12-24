<?php
/**
 * Clinic patient search box, shared by the register and the plugin's page.
 * Choosing a result puts that patient on the current sale and opens the
 * register.
 *
 * Results are built with .text(), never .html(): names come from another
 * system and are shown as data.
 */
?>
<div id="fhcp_patient_search">
    <div class="input-group input-group-sm">
        <input type="text" class="form-control" id="fhcp_patient_query" autocomplete="off"
            placeholder="<?= esc(lang('FhcpPlugin.search_placeholder'), 'attr') ?>"
            aria-label="<?= esc(lang('FhcpPlugin.search_placeholder'), 'attr') ?>">
        <span class="input-group-btn">
            <button type="button" class="btn btn-info" id="fhcp_patient_search_button">
                <span class="glyphicon glyphicon-search">&nbsp;</span><?= lang('FhcpPlugin.search') ?>
            </button>
        </span>
    </div>
    <div id="fhcp_patient_results" class="list-group" style="margin: .5em 0 0; text-align: left;"></div>
</div>

<script type="text/javascript">
    $(document).ready(function() {
        var $query = $('#fhcp_patient_query');
        var $results = $('#fhcp_patient_results');
        var $button = $('#fhcp_patient_search_button');
        var text = <?= json_encode([
            'none'      => lang('FhcpPlugin.no_patients_found'),
            'tooShort'  => lang('FhcpPlugin.search_too_short'),
            'searching' => lang('FhcpPlugin.searching'),
            'failed'    => lang('FhcpPlugin.clinic_unreachable'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        var latest = 0;

        var note = function(message) {
            $results.empty().append($('<div class="list-group-item text-muted">').text(message));
        };

        var select = function(patientId, $item) {
            $results.find('button').prop('disabled', true);

            $.post('<?= site_url('fhcp/patients/select') ?>', { patient_id: patientId }, function(response) {
                $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });

                if (response.success) {
                    window.location.href = '<?= site_url('sales') ?>';
                } else {
                    $results.find('button').prop('disabled', false);
                }
            }, 'json').fail(function() {
                $.notify({ message: text.failed }, { type: 'danger' });
                $results.find('button').prop('disabled', false);
            });
        };

        var search = function() {
            var query = $.trim($query.val());

            if (query.length < 2) {
                note(text.tooShort);
                return;
            }

            var request = ++latest;
            note(text.searching);

            $.get('<?= site_url('fhcp/patients/search') ?>', { q: query }, function(response) {
                // A slower, older search must not overwrite a newer one.
                if (request !== latest) {
                    return;
                }

                if (!response.success) {
                    note(response.message || text.failed);
                    return;
                }

                if (!response.items.length) {
                    note(text.none);
                    return;
                }

                $results.empty();
                $.each(response.items, function(index, patient) {
                    var $item = $('<button type="button" class="list-group-item">');
                    $item.append($('<strong>').text(patient.name || patient.patient_id));
                    $item.append($('<span class="text-muted">').text(
                        '  ' + [patient.phone, '#' + patient.patient_id].filter(Boolean).join('  ·  ')
                    ));
                    $item.on('click', function() {
                        select(patient.patient_id, $item);
                    });
                    $results.append($item);
                });
            }, 'json').fail(function() {
                if (request === latest) {
                    note(text.failed);
                }
            });
        };

        $button.on('click', search);
        $query.on('keydown', function(event) {
            if (event.which === 13) {
                event.preventDefault();
                event.stopPropagation();
                search();
            }
        });
    });
</script>
