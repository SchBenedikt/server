import type { Post } from '../types.js';
type __VLS_Props = {
    post: Post;
    allowVoting?: boolean;
    allowActions?: boolean;
};
declare const _default: import("vue").DefineComponent<__VLS_Props, {}, {}, {}, {}, import("vue").ComponentOptionsMixin, import("vue").ComponentOptionsMixin, {
    favourite: (postId: string) => any;
    boost: (postId: string) => any;
    vote: (postId: string, choices: number[]) => any;
    bookmark: (postId: string) => any;
}, string, import("vue").PublicProps, Readonly<__VLS_Props> & Readonly<{
    onFavourite?: (postId: string) => any;
    onBoost?: (postId: string) => any;
    onVote?: (postId: string, choices: number[]) => any;
    onBookmark?: (postId: string) => any;
}>, {
    allowVoting: boolean;
    allowActions: boolean;
}, {}, {}, {}, string, import("vue").ComponentProvideOptions, false, {}, any>;
export default _default;
