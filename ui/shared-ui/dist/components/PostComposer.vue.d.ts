import type { Post, PostVisibility } from '../types.js';
declare const _default: import("vue").DefineComponent<{
    inReplyToId?: string | null;
    quotedPostId?: string | null;
    defaultVisibility?: PostVisibility;
    defaultRecipientIds?: string[];
}, {}, {}, {}, {}, import("vue").ComponentOptionsMixin, import("vue").ComponentOptionsMixin, {
    created: (post: Post) => any;
    cancelReply: () => any;
    cancelQuote: () => any;
}, string, import("vue").PublicProps, Readonly<{
    inReplyToId?: string | null;
    quotedPostId?: string | null;
    defaultVisibility?: PostVisibility;
    defaultRecipientIds?: string[];
}> & Readonly<{
    onCreated?: (post: Post) => any;
    onCancelReply?: () => any;
    onCancelQuote?: () => any;
}>, {
    inReplyToId: string | null;
    quotedPostId: string | null;
    defaultVisibility: PostVisibility;
    defaultRecipientIds: string[];
}, {}, {}, {}, string, import("vue").ComponentProvideOptions, false, {}, any>;
export default _default;
