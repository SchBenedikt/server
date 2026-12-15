import type { Attachment, Post, PostVisibility } from '../types.js';
declare const _default: import("vue").DefineComponent<{
    inReplyToId?: string | null;
    quotedPostId?: string | null;
    defaultVisibility?: PostVisibility;
    defaultRecipientIds?: string[];
    defaultAttachments?: Attachment[];
}, {}, {}, {}, {}, import("vue").ComponentOptionsMixin, import("vue").ComponentOptionsMixin, {
    created: (post: Post) => any;
    cancelReply: () => any;
    cancelQuote: () => any;
}, string, import("vue").PublicProps, Readonly<{
    inReplyToId?: string | null;
    quotedPostId?: string | null;
    defaultVisibility?: PostVisibility;
    defaultRecipientIds?: string[];
    defaultAttachments?: Attachment[];
}> & Readonly<{
    onCreated?: (post: Post) => any;
    onCancelReply?: () => any;
    onCancelQuote?: () => any;
}>, {
    inReplyToId: string | null;
    quotedPostId: string | null;
    defaultVisibility: PostVisibility;
    defaultRecipientIds: string[];
    defaultAttachments: Attachment[];
}, {}, {}, {}, string, import("vue").ComponentProvideOptions, false, {}, any>;
export default _default;
