"""Operator commands. Bearer tokens are for trusted clients without interactive OAuth."""
import argparse
import secrets

from .server import database, provider


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("action", choices=["issue", "revoke", "cleanup"])
    parser.add_argument("--username")
    args = parser.parse_args()
    if args.action == "cleanup":
        with provider.store.connect() as db:
            db.execute("DELETE FROM records WHERE expires <= unixepoch()")
        print("Expired OAuth records removed.")
        return
    if not args.username:
        parser.error("--username is required")
    with database() as db:
        user = db.execute("SELECT id FROM app_user WHERE username=%s", (args.username,)).fetchone()
    if user is None:
        parser.error("Unknown username")
    if args.action == "issue":
        # A one-hour token, never a permanent credential. OAuth supports renewable access.
        with provider.store.connect() as db:
            token = provider.issue(db, "operator-issued", str(user["id"]), ["books:read"], secrets.token_hex(16))
        print(token.access_token)
    else:
        with provider.store.connect() as db:
            families = db.execute("SELECT DISTINCT family FROM records WHERE json_extract(data,'$.subject')=?",
                                  (str(user["id"]),)).fetchall()
            for (family,) in families:
                db.execute("DELETE FROM records WHERE family=?", (family,))
            # Pending codes also carry the account identity.
            db.execute("DELETE FROM records WHERE json_extract(data,'$.subject')=?", (str(user["id"]),))
        print("All agent access for this account revoked.")


if __name__ == "__main__":
    main()
