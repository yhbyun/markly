use laravel::broadcast::Channels;
use laravel::prelude::*;

use crate::models::User;

pub fn routes(channel: &mut Channels) {
    // Each user's dashboard tabs listen here for changes made in their other tabs.
    channel.private("users.{id}", own_channel);
}

async fn own_channel(Params(id): Params<u64>, user: Authenticated<User>) -> bool {
    user.id == id
}
