// A search that fails (page left open too long, for example) is sent again as an ordinary page load.
document.addEventListener('livewire:init', () => {
    window.Livewire.interceptRequest(({ onError }) => {
        onError(({ preventDefault }) => {
            const form = document.querySelector('[data-register-search]');

            if (form) {
                preventDefault();
                form.submit();
            }
        });
    });
});
