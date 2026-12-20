import hmac

from fastapi import Header, HTTPException

from app.core.config import get_internal_api_token


def authenticate(authorization: str = Header(default="")) -> None:
    token = get_internal_api_token()
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401)
