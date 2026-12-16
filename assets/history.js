$(document).on('rex:ready', function (event, container) {
    // bootstrap tooltips of the history list and of the modal (delegated, as the modal content is loaded on demand)
    container.find('.yform-history-list, #rex-yform-history-modal').tooltip({
        selector: '[data-toggle="tooltip"]'
    });
});

// content of the history modal: loaded via rex_api_yform_manager_history_view, also when switching the comparison inside the modal
$(document).on('click', 'a.yform-history-view', function (event) {
    event.preventDefault();

    var $modal = $('#rex-yform-history-modal');
    var $content = $modal.find('.modal-content');

    var showError = function (message) {
        $content.empty().append(
            $('<div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-hidden="true">&times;</button></div>')
                .append($('<h4 class="modal-title"></h4>').text(message))
        );
    };

    $.ajax({url: this.href, dataType: 'html'})
        .done(function (html, status, xhr) {
            // never insert a whole backend page (e.g. the login), its scripts would be executed again
            if (/<html[\s>]/i.test(html)) {
                showError(xhr.status + ' ' + xhr.statusText);
            } else {
                $content.html(html);
            }
        })
        .fail(function (xhr) {
            if (xhr.responseText && !/<html[\s>]/i.test(xhr.responseText)) {
                $content.html(xhr.responseText);
            } else {
                showError(xhr.status + ' ' + xhr.statusText);
            }
        })
        .always(function () {
            $modal.modal('show');
        });
});
