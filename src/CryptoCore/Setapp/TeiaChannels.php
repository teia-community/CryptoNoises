<?php

namespace CryptoCore\Setapp;

/**
 * Teia's on-chain channels and direct messages (teia.art/inbox).
 *
 * `post_message(channel_id, content, parent_id?, proof?)` writes a message; `content` holds the bytes of an ipfs://
 * URI to a {"type":"teia-channel-message","content":...} document. The `channels` bigmap keeps each channel's
 * creator, access_mode and hidden flag; `channel_admins` its admins.
 *
 * A DM is a closed channel whose only admin is somebody other than its creator: that is how teia.art opens one. Only
 * those two can post in it, so each message is addressed to the other one.
 */
class TeiaChannels
{
    public const ChannelsKTID                       = 'KT19ooSLPFxJQ5mx3kR4Qo2UY4KJDcdMdng9';
    public const ChannelUrl                         = 'https://teia.art/inbox/channels/';     // + channel id

    public const Bigmap_Channels                    = 809932;       # KT19ooSLPFxJQ5mx3kR4Qo2UY4KJDcdMdng9 / channels
    public const Bigmap_ChannelAdmins               = 809930;       # KT19ooSLPFxJQ5mx3kR4Qo2UY4KJDcdMdng9 / channel_admins
}
