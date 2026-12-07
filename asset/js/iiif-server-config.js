$(function () {

    // The options of the external image server are useless without its url.
    const url = $('#iiifserver_media_api_url');
    const dependents = $('#iiifserver_media_api_identifier_infojson, #iiifserver_media_api_support_non_image');

    function toggleDependents() {
        dependents.prop('disabled', !url.val().trim());
    }

    // Disabled checkboxes are not submitted, so they are enabled before.
    url.on('input change', toggleDependents);
    url.closest('form').on('submit', () => dependents.prop('disabled', false));
    toggleDependents();

});
