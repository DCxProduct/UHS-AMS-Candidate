<script data-navigate-once>
    (() => {
        if (window.candidateMaintenanceRedirectRegistered) return;
        window.candidateMaintenanceRedirectRegistered = true;

        const maintenanceUrl = @js(route('candidate-maintenance.show'));
        let redirecting = false;

        document.addEventListener('livewire:init', () => {
            Livewire.interceptRequest(({ onError }) => {
                onError(({ response, body, preventDefault }) => {
                    if (response?.status !== 503) return;

                    let payload;
                    try {
                        payload = JSON.parse(body);
                    } catch {
                        return;
                    }

                    // Only our maintenance response should navigate away from an open form.
                    // Other server or network failures keep Filament's normal error handling.
                    if (payload?.maintenance !== true || payload.url !== maintenanceUrl) return;

                    preventDefault();
                    if (redirecting) return;
                    redirecting = true;
                    window.location.assign(maintenanceUrl);
                });
            });
        }, { once: true });
    })();
</script>
