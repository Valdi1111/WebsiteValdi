/**
 * Spacing of the antd components on phones, for every page (see AppRoot). The defaults of antd are made for a desktop:
 * a card in a page, or a drawer, gives 24px of each side to the padding.
 *
 * A component that sets its own padding inline does not follow these values: leave the padding to the theme on phones.
 * Some components have no token for their padding and use a general one (padding, paddingLG): given here inside the
 * component, it changes that component only.
 */
export const PHONE_COMPONENTS = {
    Alert: { withDescriptionPadding: "8px 12px", withDescriptionIconSize: 18 },
    Card: { bodyPadding: 12, headerPadding: 12, headerHeight: 46, bodyPaddingSM: 8, headerPaddingSM: 8 },
    Collapse: { headerPadding: "8px 12px", contentPadding: "12px" },
    Descriptions: { padding: 8 },
    Divider: { marginLG: 16 },
    Drawer: { padding: 12, paddingLG: 12, footerPaddingInline: 12 },
    Flex: { padding: 12, paddingLG: 16 },
    Form: { itemMarginBottom: 16 },
    List: { itemPaddingSM: "8px", avatarMarginRight: 8 },
    Modal: { contentPadding: "12px" },
    Notification: { paddingMD: 12, paddingContentHorizontalLG: 12, paddingLG: 12, marginLG: 8 },
    Result: { paddingLG: 16, paddingXL: 12 },
    Space: { padding: 12, paddingLG: 16 },
    Statistic: { contentFontSize: 20 },
    Table: { cellPaddingInline: 8, cellPaddingBlock: 12, cellPaddingBlockMD: 8 },
};
