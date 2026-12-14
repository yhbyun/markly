use laravel::prelude::*;

pub fn routes(route: &mut Router) {
    // Part 1 only wires the frontend: the forms start working in part 2...
    route.redirect("/", "/login");
    route.inertia("/login", "Login");
    route.inertia("/signup", "Signup");

    route.fallback(async || laravel::abort(404));
}
