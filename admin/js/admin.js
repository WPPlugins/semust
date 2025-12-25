/**
 * SEMUST SEO Admin JavaScript
 *
 * @package SEMUST
 */

document.addEventListener('DOMContentLoaded', function() {
    var toggleBtn = document.getElementById('semust_toggle_key');
    if (toggleBtn) {
        toggleBtn.addEventListener('click', function() {
            var input = document.getElementById('semust_api_key');
            var btn = this;
            if (input.type === 'password') {
                input.type = 'text';
                btn.textContent = semustAdmin.hideText;
            } else {
                input.type = 'password';
                btn.textContent = semustAdmin.showText;
            }
        });
    }
});
