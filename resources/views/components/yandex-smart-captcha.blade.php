@props(['captchaId'])
@if (config('services.yandex.smartcaptcha.enabled'))
    @php
        $clientKey = config('services.yandex.smartcaptcha.client_key');
    @endphp
    <div
        x-data="{
            widget: null,
            token: null,
            initRetries: 0,
            init() {
                const container = document.getElementById('{{ $captchaId }}');
                if (!container) {
                    return;
                }

                if (!window.smartCaptcha) {
                    if (this.initRetries < 50) {
                        this.initRetries++;
                        setTimeout(() => this.init(), 100);
                    }
                    return;
                }

                this.widget = window.smartCaptcha.render(container, {
                    sitekey: '{{ $clientKey }}',
                    invisible: true,
                    callback: (token) => {
                        this.token = token;
                        this.dispatchSuccess();
                    },
                });
            },
            onExecuteCaptcha(event) {
                if (event.detail.captchaId !== '{{ $captchaId }}') return;
                if (this.widget === null || !window.smartCaptcha) {
                    this.init();
                    if (this.widget === null || !window.smartCaptcha) {
                        $wire.set('captchaToken', '').then(() => {
                            $wire.call('$refresh');
                        });
                        return;
                    }
                }
                window.smartCaptcha.execute(this.widget);
            },
            onResetCaptcha(event) {
                if (event.detail.captchaId !== '{{ $captchaId }}') return;
                if (this.widget !== null && window.smartCaptcha) {
                    window.smartCaptcha.destroy(this.widget);
                    this.widget = null;
                }
                this.init();
            },
            dispatchSuccess() {
                this.$dispatch('captcha-success', {
                    captchaId: '{{ $captchaId }}',
                    token: this.token
                });
            }
        }"
        x-on:execute-captcha.window="onExecuteCaptcha"
        x-on:reset-captcha.window="onResetCaptcha"
        x-modelable="token"
        {{ $attributes }}
    >
        {{-- Protect Yandex DOM from Livewire morph (wire:model.live on form fields). --}}
        <div wire:ignore>
            <div id="{{ $captchaId }}"></div>
        </div>
        <input
            name="captcha_token"
            type="hidden"
            x-model="token"
        >
    </div>
@endif
