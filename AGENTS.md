# Rules for working on this package

For AI coding agents and for people. To build an app, use the template [traderspost-php-server](https://github.com/TradersPost/traderspost-php-server) instead. It does
the same as [traderspost-go-relay](https://github.com/TradersPost/traderspost-go-relay): a change of what it does belongs in both.

`composer check` has to pass before a change is done. The README says what is in which file.

1. **A token or ticket of TradersPost never leaves the server.** Not in an answer, a log or an error, and into the store only encrypted.
2. **A call is sent once.** `tests/CallsTest.php` has a test that the HTTP client does not repeat one by itself. Keep it.
3. **One renewal of a token at a time,** in all processes together. A refresh token works once.
4. **An outage signs nobody out.** Neither TradersPost nor the store may be down and cost somebody their sign-in.
5. **Your own code runs for a person in one process at a time.** The claim is given back only when the code has stopped.
6. **Nothing blocks.** Between two waits no other code runs, so what is checked there stays true. After a wait, check it again.
7. **One slow device holds up nobody.** What is written to a device goes into its own queue.
8. **The app is told when data is old.** When the connection to TradersPost is lost, the devices are disconnected.
9. A change of what it does comes with a test, and the tests use no account and no network.
