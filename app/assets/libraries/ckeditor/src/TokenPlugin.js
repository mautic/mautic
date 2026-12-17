import { Plugin } from '@ckeditor/ckeditor5-core';
import { UIModel as Model, addListToDropdown, createDropdown } from '@ckeditor/ckeditor5-ui';
import { Collection } from '@ckeditor/ckeditor5-utils';

export default class TokenPlugin extends Plugin {
    init() {
        const editor = this.editor;
        const tokens_label = typeof editor.config._config.dynamicTokenLabel != undefined ? editor.config._config.dynamicTokenLabel : "Insert Token" ;
        editor.ui.componentFactory.add('TokenPlugin', (locale) => {
            const dropdownView = createDropdown(locale);
            dropdownView.buttonView.set({
                withText: true,
                label: tokens_label,
                tooltip: true,
            });

            const items = new Collection();
            const plugin = this;

            const resolveTokens = () => {
                const fromConfig = editor.config.get('dynamicToken');
                if (Array.isArray(fromConfig) && fromConfig.length > 0) {
                    return fromConfig;
                }
                if (
                    typeof Mautic !== 'undefined'
                    && Array.isArray(Mautic.builderTokensForCkEditor)
                    && Mautic.builderTokensForCkEditor.length > 0
                ) {
                    return Mautic.builderTokensForCkEditor;
                }

                return Array.isArray(fromConfig) ? fromConfig : [];
            };

            const addTokenItem = (item) => {
                const itemId = item.id;
                let tokenName = item.name;
                if (tokenName.startsWith('a:')) {
                    tokenName = tokenName.substring(2);
                }

                if (itemId.match(/dwc=/i)){
                    const tn = itemId.substr(5, itemId.length - 6);
                    tokenName = tokenName + ' (' + tn + ')';
                } else if (itemId.match(/contactfield=company/i) && !tokenName.match(/company/i)){
                    tokenName = 'Company ' + tokenName;
                }

                items.add({
                    type: 'button',
                    model: new Model({
                        withText: true,
                        label: tokenName,
                        id: itemId,
                    }),
                });
            };

            const fillItems = (tokenList) => {
                items.clear();
                (Array.isArray(tokenList) ? tokenList : []).forEach(addTokenItem);
            };

            fillItems(resolveTokens());

            addListToDropdown(dropdownView, items);

            dropdownView.on('change:isOpen', (evt, name, isOpen) => {
                if (!isOpen) {
                    return;
                }
                const latest = resolveTokens();
                fillItems(latest);
                if (latest.length > 0) {
                    editor.config.set('dynamicToken', latest);
                }
            });

            dropdownView.on('execute', (eventInfo) => {
                const {id, label} = eventInfo.source;
                editor.model.change(writer => {
                    let content = "<span class='atwho-inserted' data-fr-verified='true'>"+id+"</span>";
                    if (id.match(/assetlink=/i)) {
                        content = '<a title="Asset Link" href="' + id + '">' + plugin.getCleanLinkLabel(label) + '</a>';
                    } else if (id.match(/pagelink=/i)) {
                        content = '<a title="Page Link" href="' + id + '">' + plugin.getCleanLinkLabel(label) + '</a>';
                    }

                    const viewFragment = editor.data.processor.toView( content );
                    const modelFragment = editor.data.toModel( viewFragment );
                    editor.model.insertContent( modelFragment );
                });
            });

            return dropdownView;
        });
    }

    getCleanLinkLabel(label) {
        // Label format is: "Category: name (id)" - extract just "name"
        // 1. Remove prefix (everything before first ": ")
        const colonIndex = label.indexOf(': ');
        if (colonIndex !== -1) {
            label = label.substring(colonIndex + 2);
        }
        // 2. Remove ID suffix " (number)" at the end
        return label.replace(/\s+\(\d+\)$/, '');
    }
};