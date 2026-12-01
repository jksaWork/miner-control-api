# Part 2: Code review

Related: [PRD](PRD.md), [Incident write-up](INCIDENT.md), [API reference](API.md).

```php
public function update(Request $request, $id) {
    $miner = Miner::find($id);
    $miner->update($request->all());
    return response()->json($miner);
}

public function avatar(Request $request) {
    $file = $request->file('avatar');
    $path = $file->move(public_path('uploads'), $file->getClientOriginalName());
    return $path;
}
```

Both methods are short, but each one has a serious security problem. I'd block this PR until the points below are fixed.

---

## 1. `update()`

**1. Anyone can change anyone's miner.**
There is no ownership check. A logged-in customer only has to change `$id` in the URL to update another customer's miner and point its pool at their own wallet. This is the kind of change behind the 02:00 incident.
Fix: load the miner through the user, `$request->user()->miners()->findOrFail($id)`, so another customer's miner gives `404`.

**2. `$request->all()` saves whatever the client sends.**
The client can set `customer_id`, `status` or any other column, not just the pool fields. Nothing is validated either, so an empty or broken pool URL is saved as is.
Fix: a Form Request with rules for `pool_url` (`stratum+tcp://host:port`) and `worker_name`, and save only `$request->validated()`.

**3. An unknown id crashes the request.**
`Miner::find()` returns `null`, and `$miner->update()` then throws. The client gets a `500` with a stack trace instead of a `404`.
Fix: `findOrFail()` (point 1 already covers it).

**4. A change that moves money has no confirmation and no history.**
A stolen token is enough to redirect payouts, and afterwards nobody can tell who changed what, from where, or what the old value was.
Fix: a second step (a one-time code sent by email) before the change is applied, and an audit log row with the user, miner, old value, new value, IP and time, written in the same transaction.

```php
public function update(UpdateMinerPoolRequest $request, int $id): MinerResource
{
    $user = $request->user();
    $data = $request->validated();
    $clientIp = $request->ip();

    $miner = $this->minerService->changePool($user, $id, $data, $clientIp); // findOrFail + audit log, in one transaction

    return new MinerResource($miner);
}
```

In this project the change goes through two steps (request, then confirm with the code). See [`PoolChangeService`](implementation/05-services.md).

---

## 2. `avatar()`

**1. Any file is accepted.**
There is no check on type or size. Someone uploads `shell.php` and the web server runs it: that's remote code execution. An `.html` or `.svg` file gives stored XSS on our domain.
Fix: validate with `required|image|mimes:jpg,jpeg,png,webp|max:2048`.

**2. The file goes into `public/`.**
Everything in the web root is served directly, and PHP files there are executed, which is what makes point 1 so bad.
Fix: store through a disk, `$file->store('avatars', 'public')`, or a private disk with signed URLs.

**3. The client chooses the file name.**
`getClientOriginalName()` lets the client pick the extension, and two users who upload `avatar.png` overwrite each other's file.
Fix: let `store()` create a random name.

**4. It returns the server path and doesn't save it anywhere.**
The response is the full path on the server (`/var/www/html/public/uploads/...`), which leaks the folder layout and is useless to the client. The upload isn't linked to the user either, so nobody knows whose avatar it is.
Fix: save the stored path on the user and return the public URL as JSON.

```php
public function avatar(UpdateAvatarRequest $request): JsonResponse
{
    $user = $request->user();
    $file = $request->file('avatar');

    $path = $file->store('avatars', 'public'); // validated, random name, not in the code folder
    $user->avatar_path = $path;
    $user->save();

    $avatarUrl = Storage::disk('public')->url($path);

    return response()->json(['data' => ['avatar_url' => $avatarUrl]]);
}
```
