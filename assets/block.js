(() => {
    'use strict';
    const {registerBlockType} = wp.blocks;
    const {useBlockProps} = wp.blockEditor;
    const {createElement: el} = wp.element;
    const {SelectControl} = wp.components;
    const {__} = wp.i18n;

    registerBlockType('tickloom/signup-form', {
        apiVersion: 3,
        title: __('Tickloom Signup Form', 'tickloom-signups'),
        icon: 'email-alt',
        category: 'widgets',
        attributes: {formId: {type: 'number', default: 0}},
        supports: {html: false},
        edit({attributes, setAttributes}) {
            const forms = Array.isArray(window.tickloomSignupsForms) ? window.tickloomSignupsForms : [];
            const options = [{value: '0', label: __('Choose a form', 'tickloom-signups')}];
            forms.forEach(form => options.push({value: String(form.id), label: form.title}));
            if (attributes.formId && !forms.some(form => form.id === attributes.formId)) {
                options.push({value: String(attributes.formId), label: __('Previously selected form', 'tickloom-signups')});
            }
            return el('div', useBlockProps(),
                el(SelectControl, {
                    label: __('Signup form', 'tickloom-signups'),
                    options,
                    value: String(attributes.formId || 0),
                    onChange: value => setAttributes({formId: Number(value)}),
                    help: __('Select a published form. Preview the page to try the form.', 'tickloom-signups'),
                })
            );
        },
        save: () => null,
    });
})();
