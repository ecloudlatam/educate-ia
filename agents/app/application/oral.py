from dataclasses import dataclass

from app.application.ports import Voice
from app.domain.oral import Session


@dataclass(frozen=True)
class OralSessions:
    provider: Voice

    async def provision(self) -> dict:
        return await self.provider.provision_agent()

    async def session(self, request: Session | None) -> dict:
        return await self.provider.create_session(request)

    async def transcript(self, conversation_id: str, binding: str) -> dict:
        return await self.provider.fetch_transcript(conversation_id, binding)
