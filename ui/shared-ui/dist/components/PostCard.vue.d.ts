import type { Post } from '../types.js';
type __VLS_Props = {
    post: Post;
    allowVoting?: boolean;
};
declare const _default: import("vue").DefineComponent<__VLS_Props, {}, {}, {}, {}, import("vue").ComponentOptionsMixin, import("vue").ComponentOptionsMixin, {
    vote: (postId: string, choices: number[]) => any;
}, string, import("vue").PublicProps, Readonly<__VLS_Props> & Readonly<{
    onVote?: (postId: string, choices: number[]) => any;
}>, {
    allowVoting: boolean;
}, {}, {}, {}, string, import("vue").ComponentProvideOptions, false, {}, any>;
export default _default;
